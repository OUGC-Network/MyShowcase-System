"""Forum-side checks of the features the gallery relies on: authorization of every write handler, moderation of new
entries, deletion, search, attachment serving, the edit form and the main list, with the global templates.
Driven by run.py, which installs the board and calls configure() and then run()."""
import json, os, re, shutil, subprocess, sys

from front import Front, post_key, no_permission, bad_post_key, php_errors

FAILS = []
PASSES = 0
CTX = SCRATCH = BOARD = MEDIA = None
USERS = {}
G, B = '/showcase.php/gallery', '/showcase.php/blog'
HERE = os.path.dirname(os.path.abspath(__file__))


def ok(c, m):
    global PASSES
    print(('PASS ' if c else 'FAIL ') + m)
    if c:
        PASSES += 1
    else:
        FAILS.append(m)


def configure(ctx, scratch):
    """The board builder installs the plugin for the ACP; the forum side also needs the files outside inc/plugins."""
    global CTX, SCRATCH, BOARD, MEDIA
    CTX, SCRATCH, BOARD = ctx, scratch, ctx.board
    os.environ['MYSHOWCASE_BOARD_ROOT'] = BOARD
    os.environ['MYSHOWCASE_BOARD_URL'] = ctx.url
    os.environ['MYSHOWCASE_ACP_USER'] = ctx.user
    os.environ['MYSHOWCASE_ACP_PASSWORD'] = ctx.password
    MEDIA = os.path.join(scratch, 'media')
    upload = os.path.join(HERE, '..', '..', '..', 'Upload')
    for rel in ('showcase.php', 'inc/tasks/myshowcase.php', 'jscripts', 'images'):
        src, dst = os.path.join(upload, rel), os.path.join(BOARD, rel)
        if os.path.isdir(src):
            shutil.copytree(src, dst, dirs_exist_ok=True)
        else:
            shutil.copy(src, dst)


def fix(*args):
    r = subprocess.run(['php', os.path.join(HERE, 'fixture.php')] + [str(a) for a in args], cwd=BOARD, capture_output=True, text=True)
    lines = [l for l in r.stdout.splitlines() if l.strip()]
    if r.returncode or not lines:
        raise RuntimeError(f'fixture {args[0]} failed: {r.stdout[-800:]} {r.stderr[-800:]}')
    return json.loads(lines[-1])


def q(sql):
    return CTX.query(sql)


def one(sql):
    r = q(sql)
    return r[0][0] if r else ''


def sid(route):
    return int(one(f"select showcase_id from mybb_myshowcase_config where route_identifier='{route}'") or 0)


def field_id(route, key):
    return int(one(f"select f.field_id from mybb_myshowcase_fields f, mybb_myshowcase_config c where c.route_identifier='{route}' "
                   f"and f.collection_id=c.collection_id and f.field_key='{key}'") or 0)


def option_id(route, label):
    return one(f"select d.field_data_id from mybb_myshowcase_field_data d, mybb_myshowcase_config c where c.route_identifier='{route}' "
               f"and d.collection_id=c.collection_id and d.value='{label}'")


def entry(route, column, value):
    rows = q(f"select entry_id, public_id, user_id, status, is_closed, is_sticky, views, entry_slug_custom from mybb_myshowcase_data{sid(route)} "
             f"where {column}='{value}'")
    if not rows:
        return None
    k = ['entry_id', 'public_id', 'user_id', 'status', 'is_closed', 'is_sticky', 'views', 'entry_slug_custom']
    return dict(zip(k, rows[0]))


def count(table, where='1=1'):
    return int(one(f'select count(*) from {table} where {where}') or 0)


def user(name):
    f = Front(CTX.url)
    if name != 'guest':
        f.login(name, USERS[name]['password'])
    return f


def view_url(e):
    return f"{G}/view/{e['public_id']}/{e['entry_slug_custom'] or 'x'}"


def upload(client, route, field, post_hash, key, file):
    fid = field_id(route.split('/')[-1], field)
    return client.upload(f'{route}/update/{post_hash}/upload?my_post_key={key}&field_id={fid}', {'my_post_key': key, 'field_id': fid}, field,
                         os.path.join(MEDIA, file))


def create_gallery(client, title, file='photo.jpg', extra=None, key=None, category='Nature'):
    form = client.get(f'{G}/create')
    m = re.search(r'name="post_hash" value="([^"]+)"', form['body'])
    post_hash = m.group(1) if m else 'g2' + title.lower().replace(' ', '')
    k = post_key(form['body']) if key is None else key
    up = upload(client, G, 'image', post_hash, post_key(form['body']), file) if file else None
    data = {'title': title, 'caption': f'Caption of [b]{title}[/b]', 'category': option_id('gallery', category), 'post_hash': post_hash,
            'my_post_key': k, 'submit': 'Post'}
    data.update(extra or {})
    r = client.post(f'{G}/create', data)
    return {'form': form, 'upload': up, 'post': r, 'entry': entry('gallery', 'title', title), 'post_hash': post_hash}


def create_blog(client, subject):
    form = client.get(f'{B}/create')
    form_ok = form['status'] == 200 and 'id="contentForm"' in form['body']
    m = re.search(r'name="post_hash" value="([^"]+)"', form['body']) if form_ok else None
    key = post_key(form['body']) if form_ok else ''
    if not form_ok:
        return None, {'status': form['status'], 'body': form['body'], '_diag': describe_http_failure('GET', f'{B}/create', form)}
    r = client.post(f'{B}/create', {'subject': subject, 'message': f'Message of {subject}', 'category': option_id('blog', 'News') or
                                    one("select d.field_data_id from mybb_myshowcase_field_data d, mybb_myshowcase_config c where c.route_identifier='blog' and d.collection_id=c.collection_id"),
                                    'post_hash': m.group(1) if m else '', 'my_post_key': key, 'submit': 'Post'})
    row = entry('blog', 'subject', subject)
    if row is None:
        r['_diag'] = describe_http_failure('POST', f'{B}/create', r, expect_row=False,
                                           extra=f'category={option_id("blog", "News")}')
    return row, r


def moderate(client, action, entries, key=True, route=G):
    page = client.get(f'{route}/')
    data = {'action': 'inline_moderation', 'moderate': action, 'selected_entries': json.dumps([e['public_id'] for e in entries]),
            'selected_all_entries': 0}
    if key:
        data['my_post_key'] = post_key(page['body'])
    return client.post(f'{route}/', data)


def comment(client, e, message, key=True):
    page = client.get(view_url(e))
    data = {'message': message, 'post_hash': '', 'submit': 'Post'}
    post_key_found = post_key(page['body']) if key else ''
    if key:
        data['my_post_key'] = post_key_found
    r = client.post(f"{G}/view/{e['public_id']}/create/comment", data)
    r['_comment_view_status'] = page['status']
    r['_comment_view_post_key'] = bool(post_key_found)
    return r


def comment_public_id(entry_id, status=None):
    where = f"entry_id='{entry_id}'"
    if status is not None:
        where += f" and status='{status}'"
    rows = q(f"select public_id from mybb_myshowcase_comments where {where} order by comment_id")
    return rows[0][0] if rows else ''


def _sanitize_log_excerpt(text):
    text = re.sub(r'my_post_key[=:]\s*[a-f0-9]{32}', 'my_post_key=[redacted]', text, flags=re.I)
    text = re.sub(r'post_hash[=:]\s*[A-Za-z0-9_-]{8,}', 'post_hash=[redacted]', text, flags=re.I)
    return text.strip()


def tail_myshowcase_error_log(max_lines=4):
    """Recent MyShowcase lines from the scratch board error.log (plain or XML), redacted."""
    if not BOARD:
        return []
    err = os.path.join(BOARD, 'error.log')
    if not os.path.isfile(err):
        return []
    try:
        text = open(err, errors='replace').read()
    except OSError:
        return []
    plain = [l.strip() for l in text.splitlines() if 'MyShowcase:' in l]
    if plain:
        return [_sanitize_log_excerpt(l)[:220] for l in plain[-max_lines:]]
    xml = []
    for block in re.findall(r'<error>(.*?)</error>', text, re.S):
        one_line = re.sub(r'\s+', ' ', block).strip()
        if 'MyShowcase' in one_line or 'myshowcase' in one_line.lower():
            xml.append(_sanitize_log_excerpt(one_line)[:220])
    return xml[-max_lines:]


def scratch_log_locations():
    parts = []
    if SCRATCH and CTX:
        parts.append(f'scratch={SCRATCH}')
        parts.append(f'php_server_log={os.path.join(SCRATCH, f"php_{CTX.engine}.log")}')
    if BOARD:
        parts.append(f'board_error_log={os.path.join(BOARD, "error.log")}')
    parts.append('retain_logs=--keep on tests/features/http/run.py')
    return '; '.join(parts)


def describe_http_failure(method, route, response, *, expect_row=None, extra=''):
    """Sanitized HTTP failure context for unexpected 500s and failed form posts."""
    parts = [f'{method} {route}', f'http={response.get("status", "?")}']
    body = response.get('body') or ''
    if 'The request could not be completed' in body and 'error log' in body.lower():
        parts.append('signal=myshowcase_unexpected_logged')
    err = php_errors(response)
    if err:
        parts.append(f'body_signal={err}')
    summary = mybb_error_summary(body)
    if summary:
        parts.append(f'page={summary}')
    if no_permission(response):
        parts.append('permission=denied')
    elif bad_post_key(response):
        parts.append('post_key=rejected')
    elif re.search(r'inline_error|validation|required field', body, re.I):
        parts.append('validation=likely')
    if expect_row is not None and expect_row is False:
        parts.append('db_row=0')
    log_tail = tail_myshowcase_error_log()
    if log_tail:
        parts.append('log=' + ' || '.join(log_tail))
    parts.append(scratch_log_locations())
    if extra:
        parts.append(extra)
    return '; '.join(parts)


def mybb_error_summary(body):
    """Extract the human-readable MyBB 1.9 error body (alert__description), not the board title."""
    plain = re.sub(r'\s+', ' ', body)
    for pattern in (
        r'The request could not be completed[^<]{0,120}',
        r'class="alert__description"[^>]*>([^<]{1,400})',
        r'class="[^"]*alert__description[^"]*"[^>]*>([^<]{1,400})',
        r'<div[^>]*class="[^"]*error[^"]*"[^>]*>([^<]{1,240})',
        r'<blockquote[^>]*>([^<]{1,240})',
        r'class="[^"]*error[^"]*">([^<]{1,240})',
        r'MyBB has experienced an internal (?:Soft )?Error[^<]{0,120}',
        r'Authorization code mismatch[^<]{0,80}',
    ):
        match = re.search(pattern, plain, re.I)
        if match:
            text = re.sub(r'\s+', ' ', match.group(1) if match.lastindex else match.group(0)).strip()
            if text and text.lower() not in ('board message', 'error', 'unknown error'):
                return text[:200]
    match = re.search(r'<title>([^<]+)</title>', plain, re.I)
    if match:
        title = match.group(1).strip()
        if title.lower() not in ('board message', 'error', 'mybb', 'test'):
            return f'title={title[:120]}'
    return ''


def describe_comment_failure(entry, r):
    """Actionable summary when an expected comment row is missing (no secrets)."""
    total = count('mybb_myshowcase_comments', f"entry_id='{entry['entry_id']}'")
    approved = count('mybb_myshowcase_comments', f"entry_id='{entry['entry_id']}' and status='1'")
    pending = count('mybb_myshowcase_comments', f"entry_id='{entry['entry_id']}' and status='0'")
    parts = [
        f"post_http={r['status']}",
        f"view_http={r.get('_comment_view_status', '?')}",
        f"entry_id={entry['entry_id']} entry_public_id={entry['public_id']}",
        f"comment_rows total={total} approved={approved} pending={pending}",
        f"view_my_post_key={'present' if r.get('_comment_view_post_key') else 'MISSING'}",
    ]
    if r.get('url'):
        parts.append('final_url=' + r['url'].split('?')[0][-80:])
    err = php_errors(r)
    if err:
        parts.append(f"response_signal={err}")
    summary = mybb_error_summary(r['body'])
    if summary:
        parts.append(f'error_summary={summary}')
    log_tail = tail_myshowcase_error_log(2)
    if log_tail:
        parts.append('log=' + ' || '.join(log_tail))
    if no_permission(r):
        parts.append('post_body=permission_denied')
    elif bad_post_key(r):
        parts.append('post_body=authorization_code_mismatch')
    elif re.search(r'inline_errors?|error_message|validation', r['body'], re.I):
        plain = re.sub(r'\s+', ' ', r['body'])
        m = re.search(r'(?:inline_error[^<]{0,80}|error_message[^<]{0,80})', plain, re.I)
        if m:
            parts.append('hint=' + m.group(0)[:80])
    return '; '.join(parts)


# ---------------------------------------------------------------------------------------------------------------------

def setup(acp):
    print('--- setup: gallery and blog from their files, users, explicit permissions')
    adm = '/admin/index.php?module=myshowcase-json_sync'
    for kind, f in (('collection', 'collections/gallery.json'), ('collection', 'collections/blog.json')):
        acp.post(adm, {'action': 'run', 'mode': 'create', 'type': kind, 'file': f})
    for name, route in (('Gallery', 'gallery'), ('Blog', 'blog')):
        acp.post(adm, {'action': 'run', 'mode': 'create', 'type': 'showcase', 'file': f'showcases/{route}.json', 'name': name, 'route_identifier': route})
    ok(sid('gallery') > 0 and sid('blog') > 0, 'gallery and blog showcases created from their files')
    users_file = os.path.join(SCRATCH, 'users.json')
    fix('setup', users_file)
    USERS.update(json.load(open(users_file)))
    fix('media', MEDIA)
    ok(count('mybb_myshowcase_permissions', "showcase_id='0'") == 5, 'explicit permissions for guests, members, moderators, admins, moderated group')


WRITE_DEFAULTS_OFF = ['entries_can_post', 'entries_can_update', 'entries_can_copy', 'entries_can_soft_delete', 'comments_can_post',
                      'comments_can_update', 'comments_can_soft_delete', 'attachments_can_upload', 'attachments_can_update',
                      'attachments_can_soft_delete']


def defaults(acp):
    print('--- D2. permission defaults grant no write access')
    from flows import form
    fix('clear-permissions')
    path = '/admin/index.php?module=user-groups&action=edit&gid=2'
    page = acp.get(path)
    f = form(page['body'], 'action=edit')
    prefilled = {c: (f['fields'].get(f'showcase[{c}]') or [''])[0] for c in WRITE_DEFAULTS_OFF}
    ok(set(prefilled.values()) == {'0'}, f'usergroup MyShowcase tab prefills the write permissions with 0 {prefilled}')
    data = {k: (v[0] if len(v) == 1 else v) for k, v in f['fields'].items() if k not in f['disabled']}
    acp.post('/admin/index.php?module=' + f['action'].replace('&amp;', '&').split('module=')[1], data)
    stored = q("select " + ', '.join(WRITE_DEFAULTS_OFF) + " from mybb_myshowcase_permissions where group_id='2' and showcase_id='0'")
    ok(stored and set(stored[0]) == {'0'}, f'saving the tab unchanged stores 0 for every write permission {stored[:1]}')
    m1 = user('member1')
    ok(no_permission(m1.get(f'{G}/create')), 'a member cannot post until the write permission is granted')
    fix('grants')
    r = m1.get(f'{G}/create')
    ok('id="contentForm"' in r['body'], 'granted explicitly: the member gets the create form')


def _cols(table):
    if CTX.engine == 'sqlite':
        return [c[1] for c in q(f"pragma table_info('{table}')")]
    return [c[0] for c in q(f"select column_name from information_schema.columns where table_name='{table}'")]


def field_deletion(acp):
    print('--- D3. deleting a field keeps the entries and drops only the column')
    from flows import form
    fix('grants')
    # Seed an entry so the keep-entries check is meaningful, then add a free-text field on the gallery collection.
    e = create_gallery(user('member1'), 'D3 keep-me photo')['entry']
    ok(e is not None, 'seed entry for the field-deletion check')
    cid = one("select collection_id from mybb_myshowcase_config where route_identifier='gallery'")
    gsid = sid('gallery')
    before = count(f'mybb_myshowcase_data{gsid}')
    base = {'html_type': 'text', 'field_type': 'varchar', 'maximum_length': '50', 'minimum_length': '0',
            'allowed_groups_fill_type': 'all', 'allowed_groups_view_type': 'all', 'my_post_key': acp.post_key}
    page = acp.get(f'/admin/index.php?module=myshowcase-fields&action=newField&collection_id={cid}')
    f = form(page['body'], 'action=newField')
    data = {k: (v[0] if len(v) == 1 else v) for k, v in f['fields'].items() if k not in f['disabled']}
    data.update({**base, 'field_key': 'g2b_extra', 'field_label': 'Extra'})
    acp.post('/admin/index.php?module=' + f['action'].replace('&amp;', '&').split('module=')[1], data)
    fid = one(f"select field_id from mybb_myshowcase_fields where collection_id={cid} and field_key='g2b_extra'")
    ok(fid != '', 'extra field of the gallery collection is ready')
    # Creating a field does not alter an existing data table; add the column the way create_table would.
    if 'g2b_extra' not in _cols(f'mybb_myshowcase_data{gsid}'):
        CTX.execute(f"alter table mybb_myshowcase_data{gsid} add column g2b_extra varchar(50) not null default ''")
    ok('g2b_extra' in _cols(f'mybb_myshowcase_data{gsid}'), 'the showcase data table has the field column')
    page = acp.get(f'/admin/index.php?module=myshowcase-fields&action=delete_field&field_id={fid}&collection_id={cid}')
    ok('The values stored in this field are lost' in page['body'] and 'The entries themselves are kept' in page['body']
       and 'Gallery' in page['body'], 'confirmation lists the showcases and says the entries are kept')
    f = form(page['body'], 'delete_field')
    data = {k: (v[0] if len(v) == 1 else v) for k, v in f['fields'].items()}
    data['my_post_key'] = acp.post_key
    acp.post('/admin/index.php?module=' + f['action'].replace('&amp;', '&').split('module=')[1], data)
    ok(one(f"select field_id from mybb_myshowcase_fields where field_id={fid}") == '', 'the field row is gone')
    ok('g2b_extra' not in _cols(f'mybb_myshowcase_data{gsid}'), 'the column is gone from the showcase data table')
    ok(count(f'mybb_myshowcase_data{gsid}') == before and entry('gallery', 'title', 'D3 keep-me photo') is not None,
       'every entry of the showcase is still there')


def security():
    print('--- 1. authorization of the write handlers')
    guest, m1, m2, mod = user('guest'), user('member1'), user('member2'), user('mod1')

    r = guest.get(f'{G}/create')
    ok(no_permission(r) and 'id="contentForm"' not in r['body'], 'guest create form: no-permission page, no form')
    before = count(f"mybb_myshowcase_data{sid('gallery')}")
    files_before = count('mybb_myshowcase_attachments')
    r = guest.post(f'{G}/create', {'title': 'Guest entry', 'category': option_id('gallery', 'Nature'), 'post_hash': 'guesthash1',
                                   'my_post_key': post_key(r['body']), 'submit': 'Post'})
    ok(no_permission(r) and count(f"mybb_myshowcase_data{sid('gallery')}") == before, 'guest POST create refused, nothing stored')
    r = upload(guest, G, 'image', 'guesthash1', post_key(guest.get(f'{G}/')['body']), 'photo.jpg')
    ok(count('mybb_myshowcase_attachments') == files_before and r['status'] >= 400, f'guest upload refused, no attachment [{r["status"]}]')

    e1 = create_gallery(m1, 'Member one photo')['entry']
    e2 = create_gallery(m2, 'Member two photo', 'graphic.png')['entry']
    ok(e1 is not None and e2 is not None and e1['status'] == '1', 'members create entries (no moderation for them)')

    for action in ('open', 'close', 'stick', 'unstick', 'approve', 'unapprove', 'copy', 'soft_delete', 'restore', 'delete'):
        r = moderate(m2, action, [e1])
        after = entry('gallery', 'entry_id', e1['entry_id'])
        ok(no_permission(r) and after is not None and (after['status'], after['is_closed'], after['is_sticky']) == (e1['status'], e1['is_closed'], e1['is_sticky']),
           f'member without moderation rights: inline {action} refused, entry unchanged')
    r = moderate(m2, 'soft_delete', [e2])
    ok(no_permission(r) and entry('gallery', 'entry_id', e2['entry_id'])['status'] == '1', 'member: inline soft delete of an own entry refused without the permission')

    r = m2.get(f"{G}/update/{e1['public_id']}")
    ok(no_permission(r) and 'id="contentForm"' not in r['body'], "member: another user's edit form refused")
    r = m2.post(f"{G}/update/{e1['public_id']}", {'title': 'Hijacked', 'category': option_id('gallery', 'Nature'),
                                                    'my_post_key': post_key(m2.get(f'{G}/')['body']), 'submit': 'Post'})
    ok(no_permission(r) and entry('gallery', 'title', 'Hijacked') is None, "member: another user's entry not changed by a forged POST")
    files_before = count('mybb_myshowcase_attachments', f"entry_id='{e1['entry_id']}'")
    k = post_key(m2.get(f'{G}/')['body'])
    r = m2.upload(f"{G}/api/view/{e1['public_id']}/upload?my_post_key={k}&field_id={field_id('gallery', 'image')}",
                  {'my_post_key': k, 'field_id': field_id('gallery', 'image')}, 'image', os.path.join(MEDIA, 'static.gif'))
    ok(r['status'] >= 400 and count('mybb_myshowcase_attachments', f"entry_id='{e1['entry_id']}'") == files_before,
       f"member: upload to another user's entry refused [{r['status']}]")

    # Missing post key on every write handler.
    r = create_gallery(m1, 'No key entry', key='')
    ok(bad_post_key(r['post']) and r['entry'] is None, 'create without my_post_key refused')
    r = m1.post(f"{G}/update/{e1['public_id']}", {'title': 'No key edit', 'category': option_id('gallery', 'Nature'), 'submit': 'Post'})
    ok(bad_post_key(r) and entry('gallery', 'title', 'No key edit') is None, 'edit without my_post_key refused')
    r = moderate(mod, 'close', [e1], key=False)
    ok(bad_post_key(r) and entry('gallery', 'entry_id', e1['entry_id'])['is_closed'] == '0', 'inline moderation without my_post_key refused')
    comments_before = count('mybb_myshowcase_comments')
    r = comment(m1, e1, 'No key comment', key=False)
    ok(bad_post_key(r) and count('mybb_myshowcase_comments') == comments_before, 'comment without my_post_key refused')
    r = upload(m1, G, 'image', 'nokeyhash1', '', 'photo.jpg')
    ok(r['status'] == 403 and count('mybb_myshowcase_attachments', "post_hash='nokeyhash1'") == 0, f'upload without my_post_key refused with 403 [{r["status"]}]')
    r = m1.get(f"{view_url(e1)}?action=subscribe")
    ok(bad_post_key(r) and count('mybb_myshowcase_subscriptions', f"entry_id='{e1['entry_id']}'") == 0, 'subscribe without my_post_key refused')
    r = mod.get(f"{G}/update/{e1['public_id']}?delete=2")
    ok(bad_post_key(r) and entry('gallery', 'entry_id', e1['entry_id']) is not None, 'entry page delete without my_post_key refused')

    # The form cannot set the columns the code owns.
    r = create_gallery(m1, 'Forged columns', extra={'user_id': USERS['member2']['uid'], 'status': 2, 'views': 999, 'is_sticky': 1,
                                                     'public_id': 'forged'})
    e = r['entry']
    ok(e is not None and int(e['user_id']) == USERS['member1']['uid'] and (e['status'], e['views'], e['is_sticky']) == ('1', '0', '0')
       and e['public_id'] != 'forged', 'create: user_id, status, views, is_sticky and public_id from the form are ignored')

    # Comments.
    r = comment(m2, e1, 'A visible comment by member two')
    comment_ok = count('mybb_myshowcase_comments', f"entry_id='{e1['entry_id']}' and status='1'") == 1
    ok(comment_ok, 'member comments on an entry' + ('' if comment_ok else f' [{describe_comment_failure(e1, r)}]'))
    c = comment_public_id(e1['entry_id'])
    ok(c != '', 'member comment row has a public_id for follow-up checks' + ('' if c else f' [{describe_comment_failure(e1, r)}]'))
    if comment_ok and c:
        page = m1.get(view_url(e1))
        r = m1.post(f"{G}/view/{e1['public_id']}/update/comment/{c}", {'message': 'Edited by someone else', 'my_post_key': post_key(page['body']), 'submit': 'Post'})
        ok(no_permission(r) and count('mybb_myshowcase_comments', "message='Edited by someone else'") == 0, "member: another user's comment cannot be edited")
        r = m2.post(f"{G}/view/{e2['public_id']}/update/comment/{c}", {'message': 'Moved', 'my_post_key': post_key(page['body']), 'submit': 'Post'})
        ok(count('mybb_myshowcase_comments', f"public_id='{c}' and entry_id='{e1['entry_id']}'") == 1 and count('mybb_myshowcase_comments', "message='Moved'") == 0,
           "a comment cannot be edited (or moved) through another entry's address")
    else:
        ok(False, "member: another user's comment cannot be edited [blocked: comment prerequisite missing]")
        ok(False, "a comment cannot be edited (or moved) through another entry's address [blocked: comment prerequisite missing]")
    moderate(mod, 'close', [e1])
    ok(entry('gallery', 'entry_id', e1['entry_id'])['is_closed'] == '1', 'moderator: inline close')
    r = comment(m2, e1, 'Comment on a closed entry')
    ok(count('mybb_myshowcase_comments', "message='Comment on a closed entry'") == 0, 'comment on a closed entry refused')
    moderate(mod, 'open', [e1])
    ok(entry('gallery', 'entry_id', e1['entry_id'])['is_closed'] == '0', 'moderator: inline open')
    moderate(mod, 'stick', [e1])
    ok(entry('gallery', 'entry_id', e1['entry_id'])['is_sticky'] == '1', 'moderator: inline stick')
    moderate(mod, 'unstick', [e1])
    ok(entry('gallery', 'entry_id', e1['entry_id'])['is_sticky'] == '0', 'moderator: inline unstick')

    page = guest.get(view_url(e1))
    r = guest.get(f"{view_url(e1)}?action=subscribe&my_post_key={post_key(page['body'])}")
    ok(no_permission(r) and count('mybb_myshowcase_subscriptions', f"entry_id='{e1['entry_id']}' and user_id='0'") == 0, 'guest subscription refused')

    # D1 templates: moderator controls of the entry page use entry_moderator, not "view entries".
    member_page = m1.get(view_url(e1))['body']
    mod_page = mod.get(view_url(e1))['body']
    ok('moderator_options_selector' not in member_page and 'name="modoptions[closethread]"' not in member_page,
       'member: entry page has no inline moderation or close/sticky options')
    ok('moderator_options_selector' in mod_page and 'name="modoptions[closethread]"' in mod_page,
       'moderator: entry page shows inline moderation and close/sticky options')
    ok('moderation.php' not in mod_page.split('id="moderator_optselect_a_toolions"')[0][-400:] and 'action="moderation.php"' not in mod_page
       and f"/update/{e1['public_id']}" in mod_page and 'Thread.deletePost' not in mod_page,
       'entry-page moderation form and soft-delete link use plugin endpoints, not moderation.php or core JS')
    # L2: the entry-page form closes the entry through the plugin with the post key and D1 checks.
    r = m2.post(f"{G}/update/{e1['public_id']}", {'action': 'close', 'my_post_key': post_key(m2.get(view_url(e1))['body'])})
    ok(no_permission(r) and entry('gallery', 'entry_id', e1['entry_id'])['is_closed'] == '0', "member cannot close another user's entry from the entry page")
    r = mod.post(f"{G}/update/{e1['public_id']}", {'action': 'close'})
    ok(bad_post_key(r) and entry('gallery', 'entry_id', e1['entry_id'])['is_closed'] == '0', 'entry-page close without my_post_key refused')
    mod.post(f"{G}/update/{e1['public_id']}", {'action': 'close', 'my_post_key': post_key(mod_page)})
    ok(entry('gallery', 'entry_id', e1['entry_id'])['is_closed'] == '1', 'moderator closes the entry from the entry-page form')
    mod.post(f"{G}/update/{e1['public_id']}", {'action': 'open', 'my_post_key': post_key(mod_page)})
    ok(entry('gallery', 'entry_id', e1['entry_id'])['is_closed'] == '0', 'moderator opens it again')
    ok('value="copy"' not in mod.get(f'{G}/')['body'] and 'value="copy"' not in mod_page, 'main list and entry page hide the unimplemented copy action')
    # L1: comment soft delete through the plugin endpoint with the post key and D1 checks.
    cslug = comment_public_id(e1['entry_id'], '1') if comment_ok else ''
    ok(cslug != '', 'comment public_id available before moderation delete checks' + ('' if cslug else ' [blocked: comment prerequisite missing]'))
    if comment_ok and cslug:
        r = mod.get(f"{G}/view/{e1['public_id']}/update/comment/{cslug}?delete=1")
        ok(bad_post_key(r) and count('mybb_myshowcase_comments', f"public_id='{cslug}' and status='1'") == 1,
           'comment soft delete without my_post_key is refused')
        r = m1.get(f"{G}/view/{e1['public_id']}/update/comment/{cslug}?delete=1&my_post_key={post_key(m1.get(view_url(e1))['body'])}")
        ok(no_permission(r) and count('mybb_myshowcase_comments', f"public_id='{cslug}' and status='1'") == 1,
           "member cannot soft-delete another user's comment")
        mod.get(f"{G}/view/{e1['public_id']}/update/comment/{cslug}?delete=1&my_post_key={post_key(mod_page)}")
        ok(count('mybb_myshowcase_comments', f"public_id='{cslug}' and status='2'") == 1, 'moderator soft-deletes a comment through the plugin')
        page = mod.get(view_url(e1))['body']
        ok(f"/update/comment/{cslug}?action=restore" in page.replace('&amp;', '&') and 'editpost.php' not in page,
           'deleted comment shows a plugin restore link to moderators, no editpost.php')
        r = m1.get(f"{G}/view/{e1['public_id']}/update/comment/{cslug}?action=restore&my_post_key={post_key(m1.get(view_url(e1))['body'])}")
        ok(count('mybb_myshowcase_comments', f"public_id='{cslug}' and status='2'") == 1 and 'restored' not in r['body'].lower(),
           "member cannot restore another user's comment")
        mod.get(f"{G}/view/{e1['public_id']}/update/comment/{cslug}?action=restore&my_post_key={post_key(page)}")
        ok(count('mybb_myshowcase_comments', f"public_id='{cslug}' and status='1'") == 1, 'moderator restores the comment through the plugin')
        mod.get(f"{G}/view/{e1['public_id']}/update/comment/{cslug}?delete=2&my_post_key={post_key(mod_page)}")
        ok(count('mybb_myshowcase_comments', f"public_id='{cslug}'") == 0, 'moderator hard-deletes the comment through the plugin')
    else:
        for label in (
            'comment soft delete without my_post_key is refused',
            "member cannot soft-delete another user's comment",
            'moderator soft-deletes a comment through the plugin',
            'deleted comment shows a plugin restore link to moderators, no editpost.php',
            "member cannot restore another user's comment",
            'moderator restores the comment through the plugin',
            'moderator hard-deletes the comment through the plugin',
        ):
            ok(False, f'{label} [blocked: comment prerequisite missing]')
    # L5: day-threshold filter compares dateline as a date.
    keep_title = 'Member one photo'
    old = create_gallery(m1, 'Threshold old photo')['entry']
    if CTX.engine == 'sqlite':
        CTX.execute(f"update mybb_myshowcase_data{sid('gallery')} set dateline=datetime('now','-10 days') where entry_id={old['entry_id']}")
    elif CTX.engine == 'mysql':
        CTX.execute(f"update mybb_myshowcase_data{sid('gallery')} set dateline=UTC_TIMESTAMP() - INTERVAL 10 DAY where entry_id={old['entry_id']}")
    else:
        CTX.execute(f"update mybb_myshowcase_data{sid('gallery')} set dateline=(CURRENT_TIMESTAMP AT TIME ZONE 'UTC') - INTERVAL '10 days' where entry_id={old['entry_id']}")
    body = m1.get(f'{G}/?threshold[days]=1')['body']
    ok(keep_title in body and 'Threshold old photo' not in body, 'day-threshold filter keeps recent entries and drops older ones')
    # L4: the portal template links entries the same way as the main list (showcase_url + route).
    href = fix('portal-render', 'gallery')['href']
    ok('/showcase.php/gallery/view/' in href, f'portal widget entry link includes showcase.php [{href}]')
    return e1, e2


def moderation(e1):
    print('--- 2. moderation of new entries')
    guest, m2, q1, mod = user('guest'), user('member2'), user('modq1'), user('mod1')
    r = create_gallery(q1, 'Waiting photo', extra={'status': 1})
    e = r['entry']
    ok(e is not None and e['status'] == '0', 'entry of the moderated group waits for approval (status 0, forged status ignored)')
    ok('Waiting photo' not in guest.get(f'{G}/')['body'] and 'Waiting photo' not in m2.get(f'{G}/')['body'], 'hidden from guests and other members in the main list')
    ok('Waiting photo' not in m2.get(f'{G}/?keywords=Waiting')['body'], 'hidden from other members in the search')
    fix('permission', 2, 'entries_can_view_unapproved', 1)
    ok('Waiting photo' not in m2.get(f'{G}/')['body'], 'hidden from members with "view unapproved" (their own entries only), the column default')
    fix('permission', 2, 'entries_can_view_unapproved', 0)
    r = m2.get(view_url(e))
    ok('Waiting photo' not in r['body'], 'entry page refused to other members')
    # Documents/visibility.md, Entries: an awaiting entry needs entries_can_view_unapproved, and a member without it sees no entry of
    # that status, not even their own. The moderated group does not have the permission (grants of the fixture), so the author is
    # refused; with the permission the author sees their own entry (own entries only), in the list and on the entry page.
    ok('Waiting photo' not in q1.get(f'{G}/')['body'] and 'Waiting photo' not in q1.get(view_url(e))['body'],
       "awaiting entry hidden from its author without entries_can_view_unapproved (visibility.md, Entries)")
    moderated_gid = int(one("select gid from mybb_usergroups where title='Moderated members'"))
    fix('permission', moderated_gid, 'entries_can_view_unapproved', 1)
    ok('Waiting photo' in q1.get(f'{G}/')['body'] and 'Waiting photo' in q1.get(view_url(e))['body'],
       'visible to its author with entries_can_view_unapproved (list and entry page; visibility.md, Entries)')
    fix('permission', moderated_gid, 'entries_can_view_unapproved', 0)
    r = mod.get(f'{G}/?unapproved=1')
    ok('Waiting photo' in r['body'] and 'Member one photo' not in r['body'], 'moderator: approval queue lists only the waiting entries')
    ok('unapproved entries' in mod.get(f'{G}/')['body'], 'moderator: main list links to the approval queue')
    ok('Waiting photo' in mod.get(view_url(e))['body'], 'moderator sees the waiting entry')
    moderate(mod, 'approve', [e])
    ok(entry('gallery', 'entry_id', e['entry_id'])['status'] == '1' and 'Waiting photo' in guest.get(f'{G}/')['body'], 'approved: visible to everyone')
    fix('permission', 3, 'entries_moderate_new', 1)
    b = create_gallery(mod, 'Bypassing photo')['entry']
    ok(b is not None and b['status'] == '1', 'moderated group with "bypass moderation": new entry visible at once')
    fix('permission', 3, 'entries_moderate_new', 0)
    r = comment(q1, e1, 'Waiting comment')
    ok(count('mybb_myshowcase_comments', "message='Waiting comment' and status='0'") == 1, 'comment of the moderated group waits for approval')
    ok('Waiting comment' not in m2.get(view_url(e1))['body'] and 'Waiting comment' in mod.get(view_url(e1))['body'], 'waiting comment: hidden from members, shown to moderators')
    return e


def search(e1):
    print('--- 4. search')
    m2, guest, mod = user('member2'), user('guest'), user('mod1')
    r = m2.get(f'{G}/?keywords=' + 'Member')
    ok(r['status'] == 200 and not php_errors(r) and 'Member one photo' in r['body'] and 'Member two photo' in r['body'], 'keyword search on the title')
    r = m2.get(f'{G}/?keywords=Nature')
    ok(r['status'] == 200 and not php_errors(r) and 'Member one photo' in r['body'], 'keyword search on a category label')
    r = m2.get(f'{G}/search?keywords=Member')
    ok(r['status'] == 200 and not php_errors(r) and 'Member one photo' in r['body'], f'/search answers 200 with results [{r["status"]}]')
    r = guest.get(f'{G}/search')
    ok(r['status'] == 200 and not php_errors(r), '/search without keywords answers 200')
    moderate(mod, 'soft_delete', [e1])
    ok('Member one photo' not in m2.get(f'{G}/search?keywords=Member')['body'], 'soft-deleted entry excluded from the search of other users')
    ok('Member one photo' in mod.get(f'{G}/search?keywords=Member')['body'], 'moderator with view-deleted finds it')
    moderate(mod, 'restore', [e1])
    ok(entry('gallery', 'entry_id', e1['entry_id'])['status'] == '1', 'restore brings it back')


def attachments():
    print('--- 5. attachment and thumbnail serving')
    m1, m2, guest = user('member1'), user('member2'), user('guest')
    e = create_gallery(m1, 'Webp photo', 'image.webp')['entry']
    a = q(f"select public_id, attachment_name, thumbnail_name from mybb_myshowcase_attachments where entry_id='{e['entry_id']}'")[0]
    ok(a[2] == '', 'the WebP image has no thumbnail')
    thumb, orig = f'{G}/thumbnail/{a[0]}/{a[1]}', f'{G}/attachment/{a[0]}/{a[1]}'
    for who, c in (('guest', guest), ('member2', m2), ('owner', m1)):
        t, o = c.get(thumb), c.get(orig)
        ok(t['status'] == 200 and t['type'].startswith('image/webp') and o['status'] == 200 and t['raw'] == o['raw'],
           f'{who}: thumbnail without a thumbnail falls back to the original [{t["status"]} {t["type"]}]')
    j = create_gallery(m1, 'Jpeg photo', 'photo.jpg')['entry']
    b = q(f"select public_id, attachment_name, thumbnail_name from mybb_myshowcase_attachments where entry_id='{j['entry_id']}'")[0]
    ok(b[2] != '' and m2.get(f'{G}/thumbnail/{b[0]}/{b[1]}')['status'] == 200, 'a real thumbnail is served')
    fix('permission', 1, 'attachments_can_download', 0)
    fix('permission', 2, 'attachments_can_download', 0)
    for who, c in (('guest', guest), ('member2', m2)):
        # A thumbnail needs no download permission (the design record, T35, and AttachmentAccess::decide()): the thumbnail and
        # the fallback thumbnail are served, the full file is refused
        t, o = c.get(f'{G}/thumbnail/{b[0]}/{b[1]}'), c.get(f'{G}/attachment/{b[0]}/{b[1]}')
        ok(t['status'] == 200 and o['status'] == 403, f'{who} without the download permission: thumbnail served, file 403 [{t["status"]} {o["status"]}]')
        t = c.get(thumb)
        ok(t['status'] == 200, f'{who} without the download permission: fallback thumbnail served [{t["status"]}]')
    t, o = m1.get(f'{G}/thumbnail/{b[0]}/{b[1]}'), m1.get(f'{G}/attachment/{b[0]}/{b[1]}')
    ok(t['status'] == 200 and o['status'] == 200, f'owner without the download permission still gets both [{t["status"]} {o["status"]}]')
    fix('permission', 1, 'attachments_can_download', 1)
    fix('permission', 2, 'attachments_can_download', 1)
    r = guest.get(f'{G}/thumbnail/{b[0]}/nope.jpg')
    ok(r['status'] == 404, f'unknown attachment: 404, not 503 [{r["status"]}]')
    page = guest.get(view_url(j))
    src = re.findall(r'<img\s[^>]*src="([^"]*/(?:attachment|thumbnail)/[^"]+)"', page['body'])
    loaded = guest.get(src[0]) if src else {'status': 0, 'type': ''}
    ok(page['status'] == 200 and src and loaded['status'] == 200 and loaded['type'].startswith('image/'),
       f'entry page: the image address loads [{src[:1]} {loaded["status"]}]')
    return j


def _edit_attachment_diag(form, attachment_id, attachment_name):
    body = form['body']
    if form['status'] >= 500 or 'The request could not be completed' in body:
        return describe_http_failure('GET', f'{G}/update/<entry>', form)
    parts = [f"http={form['status']}"]
    if php_errors(form):
        parts.append(f"signal={php_errors(form)}")
    parts.append(f"name_in_body={attachment_name in body}")
    parts.append(f"remove_ctl={f'name=\"remove_attachments[]\" value=\"{attachment_id}\"' in body}")
    parts.append(f"uploaded_attachment={('uploaded-attachment' in body)}")
    summary = mybb_error_summary(body)
    if summary:
        parts.append(f'page={summary}')
    log_tail = tail_myshowcase_error_log(2)
    if log_tail:
        parts.append('log=' + ' || '.join(log_tail))
    return '; '.join(parts)


def edit_form(j):
    print('--- 5c. edit form keeps or replaces the image')
    m1 = user('member1')
    old = q(f"select attachment_id, file_name, attachment_name from mybb_myshowcase_attachments where entry_id='{j['entry_id']}'")[0]
    form = m1.get(f"{G}/update/{j['public_id']}")
    form_ok = form['status'] == 200 and 'id="contentForm"' in form['body'] and post_key(form['body'])
    ok(form_ok, 'edit form loads with contentForm and post key' + ('' if form_ok else f' [{_edit_attachment_diag(form, old[0], old[2])}]'))
    if not form_ok:
        ok(False, 'edit form lists the attached image with a remove control [blocked: edit form GET failed]')
        ok(False, 'saving without removing keeps the image [blocked: edit form GET failed]')
        ok(False, 'removing the only image of a required field is refused, the image stays [blocked: edit form GET failed]')
        ok(False, 'owner uploads a new image to the entry [blocked: edit form GET failed]')
        ok(False, 'replace: the old image row and file are gone, the new one stays [blocked: edit form GET failed]')
        ok(False, "the id of another entry's file in the form removes nothing [blocked: edit form GET failed]")
        return
    remove_ok = old[2] in form['body'] and f'name="remove_attachments[]" value="{old[0]}"' in form['body']
    ok(remove_ok, 'edit form lists the attached image with a remove control' + ('' if remove_ok else f' [{_edit_attachment_diag(form, old[0], old[2])}]'))
    # the gallery's subject is its title (decision D204): an update without it is refused as a whole
    data = {'subject': 'Jpeg photo', 'title': 'Jpeg photo', 'caption': 'kept', 'category': option_id('gallery', 'Nature'), 'my_post_key': post_key(form['body']), 'submit': 'Post'}
    m1.post(f"{G}/update/{j['public_id']}", data)
    ok(count('mybb_myshowcase_attachments', f"attachment_id='{old[0]}'") == 1, 'saving without removing keeps the image')
    r = m1.post(f"{G}/update/{j['public_id']}", dict(data, **{'remove_attachments[]': old[0]}))
    remove_refused = 'A required field is missing' in r['body'] and count('mybb_myshowcase_attachments', f"attachment_id='{old[0]}'") == 1
    kept = count('mybb_myshowcase_attachments', f"attachment_id='{old[0]}'")
    ok(remove_refused,
       'removing the only image of a required field is refused, the image stays'
       + ('' if remove_refused else f' [post_http={r["status"]}; kept_rows={kept}]'))
    k = post_key(form['body'])
    up = m1.upload(f"{G}/api/view/{j['public_id']}/upload?my_post_key={k}&field_id={field_id('gallery', 'image')}",
                   {'my_post_key': k, 'field_id': field_id('gallery', 'image')}, 'image', os.path.join(MEDIA, 'second.jpg'))
    ok(up['status'] == 200, f'owner uploads a new image to the entry [{up["status"]}]')
    m1.post(f"{G}/update/{j['public_id']}", dict(data, **{'remove_attachments[]': old[0]}))
    left = q(f"select attachment_name from mybb_myshowcase_attachments where entry_id='{j['entry_id']}'")
    replace_ok = left == [('second.jpg',)] and not os.path.exists(os.path.join(BOARD, 'uploads', 'myshowcase', old[1]))
    ok(replace_ok,
       'replace: the old image row and file are gone, the new one stays'
       + ('' if replace_ok else f" [rows={left}; old_file_exists={os.path.exists(os.path.join(BOARD, 'uploads', 'myshowcase', old[1]))}]"))
    other = one(f"select attachment_id from mybb_myshowcase_attachments where entry_id='{entry('gallery', 'title', 'Member two photo')['entry_id']}'")
    m1.post(f"{G}/update/{j['public_id']}", dict(data, **{'remove_attachments[]': other}))
    ok(count('mybb_myshowcase_attachments', f"attachment_id='{other}'") == 1, "the id of another entry's file in the form removes nothing")


def main_list():
    print('--- 6. main list with the global templates')
    m2 = user('member2')
    r = m2.get(f'{G}/')
    e = entry('gallery', 'title', 'Member one photo')
    ok(r['status'] == 200 and not php_errors(r), 'gallery main list renders')
    ok(f"/view/{e['public_id']}/" in r['body'] and 'thread__subject' in r['body'], 'row: subject linked to the entry')
    ok('member1' in r['body'] and 'thread__author' in r['body'], 'row: author')
    ok('thread__date' in r['body'] and 'thread__replies' in r['body'], 'row: date and comment count')
    ok(re.search(r'<a [^>]*href="[^"]*/view/[^"]+"[^>]*class="thread__image"[^>]*>\s*<img [^>]*src="[^"]*/(thumbnail|attachment)/', r['body']) is not None,
       'row: thumbnail of the first image, linked to the entry')
    ok(re.search(r'---\d{9,}---', r['body']) is None, 'no leftover debug output')
    be, br = create_blog(user('member1'), 'A blog post')
    blog_ok = be is not None
    ok(blog_ok, 'blog main list prerequisite: entry created through form'
       + ('' if blog_ok else f' [{br.get("_diag", describe_http_failure("POST", f"{B}/create", br))}]'))
    r = m2.get(f'{B}/')
    list_ok = blog_ok and r['status'] == 200 and not php_errors(r) and 'A blog post' in r['body'] and 'thread__image' not in r['body']
    ok(list_ok, 'blog main list: rows without an image block, no errors'
       + ('' if list_ok else f' [http={r["status"]}; blog_entry={"ok" if blog_ok else "missing"}]'))
    r = m2.get(f'{B}/?keywords=blog')
    search_ok = blog_ok and r['status'] == 200 and not php_errors(r) and f"/view/{be['public_id']}/" in r['body'] and 'highlight' in r['body']
    ok(search_ok, 'blog: keyword search on the entry subject, highlighted'
       + ('' if search_ok else f' [http={r["status"]}; blocked={"yes" if not blog_ok else "no"}]'))
    return be


def template_set():
    print('--- custom template set without the changed templates')
    d = os.path.join(BOARD, 'inc', 'plugins', 'myshowcase', 'view', 'templates', 'g2set')
    os.makedirs(d, exist_ok=True)
    open(os.path.join(d, 'pageAccess.twig'), 'w').write('<p>g2set</p>')
    try:
        fix('template-set', 'gallery', 'g2set')
        m2 = user('member2')
        r = m2.get(f'{G}/')
        ok(r['status'] == 200 and not php_errors(r) and 'class="thread__image"' in r['body'], 'main list falls back to the global templates')
        e = entry('gallery', 'title', 'Member one photo')
        r = m2.get(view_url(e))
        ok(r['status'] == 200 and not php_errors(r), 'entry page falls back to the global templates')
    finally:
        fix('template-set', 'gallery', '')
        shutil.rmtree(d, ignore_errors=True)


def deletion(e2):
    print('--- 3. deleting entries on every path')
    m1, m2, mod, leaver = user('member1'), user('member2'), user('mod1'), user('leaver')
    files = lambda eid: [r[0] for r in q(f"select file_name from mybb_myshowcase_attachments where entry_id='{eid}'")] + \
        [r[0] for r in q(f"select thumbnail_name from mybb_myshowcase_attachments where entry_id='{eid}' and thumbnail_name<>''")]
    exists = lambda names: [n for n in names if os.path.exists(os.path.join(BOARD, 'uploads', 'myshowcase', n))]

    def dependents(eid):
        return (count('mybb_myshowcase_attachments', f"entry_id='{eid}'"), count('mybb_myshowcase_comments', f"entry_id='{eid}' and showcase_id='{sid('gallery')}'"),
                count('mybb_myshowcase_subscriptions', f"entry_id='{eid}' and showcase_id='{sid('gallery')}'"))

    # Inline hard delete.
    comment(m1, e2, 'Comment to be deleted')
    page = m2.get(view_url(e2))
    m2.get(f"{view_url(e2)}?action=subscribe&my_post_key={post_key(page['body'])}")
    names = files(e2['entry_id'])
    ok(dependents(e2['entry_id']) == (1, 1, 1) and len(exists(names)) == len(names) > 0,
       f"entry with an attachment, a comment and a subscription (attachments, comments, subscriptions {dependents(e2['entry_id'])}; files on disk {len(exists(names))} of {len(names)})")
    moderate(mod, 'delete', [e2])
    ok(entry('gallery', 'entry_id', e2['entry_id']) is None, 'inline hard delete removes the row')
    ok(dependents(e2['entry_id']) == (0, 0, 0) and exists(names) == [], 'inline hard delete removes attachments, files, thumbnails, comments, subscriptions')

    # Entry page delete.
    e = create_gallery(m1, 'Entry page delete')['entry']
    page = m1.get(view_url(e))
    r = m1.get(f"{G}/update/{e['public_id']}?delete=2&my_post_key={post_key(page['body'])}")
    ok(no_permission(r) and entry('gallery', 'entry_id', e['entry_id']) is not None, 'entry page: owner without the delete permission is refused')
    page = mod.get(view_url(e))
    names = files(e['entry_id'])
    mod.get(f"{G}/update/{e['public_id']}?delete=1&my_post_key={post_key(page['body'])}")
    ok(entry('gallery', 'entry_id', e['entry_id'])['status'] == '2', 'entry page: moderator soft delete')
    r = m1.get(f"{G}/update/{e['public_id']}")
    ok('id="contentForm"' not in r['body'], "edit form: the author without \"view deleted\" cannot open the own soft-deleted entry")
    deleted_page = mod.get(view_url(e))['body'].replace('&amp;', '&')
    # the restore link is in the form of the showcase's setting: path or friendly (update/<id>?action=restore) or query string (D268)
    restore_link = f"/update/{e['public_id']}?action=restore" in deleted_page or f"route=update/{e['public_id']}&action=restore" in deleted_page
    ok(restore_link and 'editpost.php' not in deleted_page and 'Thread.restorePost' not in deleted_page,
       'soft-deleted entry shows a plugin restore link to moderators, no editpost.php or core JS')
    mod.get(f"{G}/update/{e['public_id']}?action=restore&my_post_key={post_key(page['body'])}")
    ok(entry('gallery', 'entry_id', e['entry_id'])['status'] == '1', 'entry page: moderator restore')
    mod.get(f"{G}/update/{e['public_id']}?delete=2&my_post_key={post_key(page['body'])}")
    ok(entry('gallery', 'entry_id', e['entry_id']) is None and dependents(e['entry_id'])[0] == 0 and exists(names) == [], 'entry page: moderator hard delete removes the row and files')

    # Pruning: main_prune_age 0 leaves every entry alone; a positive age hard-deletes older rows by dateline.
    gsid = sid('gallery')
    total = count(f'mybb_myshowcase_data{gsid}')
    fix('task')
    ok(count(f'mybb_myshowcase_data{gsid}') == total, 'pruning task runs and deletes nothing when main_prune_age is 0')
    e = create_gallery(m1, 'Old photo')['entry']
    comment(m2, e, 'Comment on an old photo')
    names = files(e['entry_id'])
    keep = entry('gallery', 'title', 'Member one photo')
    # Age the entry past a one-day prune window, then run the task.
    if CTX.engine == 'sqlite':
        CTX.execute(f"update mybb_myshowcase_data{gsid} set dateline=datetime('now','-2 days') where entry_id={e['entry_id']}")
    elif CTX.engine == 'mysql':
        CTX.execute(f"update mybb_myshowcase_data{gsid} set dateline=UTC_TIMESTAMP() - INTERVAL 2 DAY where entry_id={e['entry_id']}")
    else:
        CTX.execute(f"update mybb_myshowcase_data{gsid} set dateline=(CURRENT_TIMESTAMP AT TIME ZONE 'UTC') - INTERVAL '2 days' where entry_id={e['entry_id']}")
    CTX.execute(f"update mybb_myshowcase_config set main_prune_age=1 where showcase_id={gsid}")
    fix('grants')  # rebuild the config cache so the task sees main_prune_age
    fix('task')
    ok(entry('gallery', 'entry_id', e['entry_id']) is None and dependents(e['entry_id']) == (0, 0, 0) and exists(names) == [],
       'entries older than main_prune_age are pruned with files, comments and subscriptions')
    ok(entry('gallery', 'entry_id', keep['entry_id']) is not None, 'entries inside the prune window stay')
    CTX.execute(f"update mybb_myshowcase_config set main_prune_age=0 where showcase_id={gsid}")
    fix('grants')

    # User deletion.
    e = create_gallery(leaver, 'Leaver photo')['entry']
    comment(leaver, keep, 'Comment by the leaver')
    names = files(e['entry_id'])
    others = count(f"mybb_myshowcase_data{sid('gallery')}", f"user_id<>'{USERS['leaver']['uid']}'")
    fix('delete-user', 'leaver')
    ok(entry('gallery', 'entry_id', e['entry_id']) is None and dependents(e['entry_id']) == (0, 0, 0) and exists(names) == [],
       "user deletion removes the user's entries and their dependents")
    ok(count(f"mybb_myshowcase_data{sid('gallery')}", f"user_id<>'{USERS['leaver']['uid']}'") == others, "user deletion keeps other users' entries")
    r = m2.get(view_url(keep))
    ok(r['status'] == 200 and not php_errors(r), 'an entry with a comment of the deleted user still renders')

    # Showcase deletion.
    bsid = sid('blog')
    be = entry('blog', 'subject', 'A blog post')
    comment_count = count('mybb_myshowcase_comments', f"showcase_id='{bsid}'")
    fix('delete-showcase', 'blog')
    ok(sid('blog') == 0 and count('mybb_myshowcase_comments', f"showcase_id='{bsid}'") == 0 and count('mybb_myshowcase_attachments', f"showcase_id='{bsid}'") == 0,
       'showcase deletion removes the showcase, its comments and attachments')
    ok(entry('gallery', 'title', 'Member one photo') is not None, 'showcase deletion leaves the other showcase alone')


def logs():
    print('--- logs')
    log = os.path.join(SCRATCH, f'php_{CTX.engine}.log')
    lines = [l for l in open(log, errors='replace').read().splitlines()
             if re.search(r'PHP (Warning|Notice|Fatal error|Deprecated|Parse error)', l) and 'chdir()' not in l]
    ok(not lines, 'PHP log: no warnings besides the chdir() one' + (f' ({lines[0][:200]})' if lines else ''))
    err = os.path.join(BOARD, 'error.log')
    errors = re.findall(r'<error>(.*?)</error>', open(err, errors='replace').read(), re.S) if os.path.exists(err) else []
    # MyBB itself on the command line (installer, this suite's fixture) and under PHP's built-in server.
    environment = ('bin/cli', 'REMOTE_ADDR', 'QUERY_STRING', 'uploads/avatars')
    mine = [re.sub(r'\s+', ' ', e)[:300] for e in errors if not any(n in e for n in environment)]
    ok(not mine, f'MyBB error log: no MyShowcase errors or warnings ({len(errors)} environment entries)' + (f' ({mine[0]})' if mine else ''))


def _blog_b0_blocked(reason):
    ok(False, f'blog post with every field created through the form [blocked: {reason}]')
    ok(False, 'every blog field stored as entered [blocked: blog prerequisite missing]')
    ok(False, 'entry page shows the page description, the series and the original source [blocked: blog prerequisite missing]')
    ok(False, 'list shows the summary and not the page description [blocked: blog prerequisite missing]')
    ok(False, 'blog: cover image not http(s) is refused, nothing stored [blocked: blog prerequisite missing]')
    ok(False, 'the refusal names the field with a readable message [blocked: blog prerequisite missing]')
    ok(False, 'a script in the summary is rendered escaped [blocked: blog prerequisite missing]')


def blog_fields():
    """The nine blog fields through the real form: stored, refused when out of range, shown according to their
    visibility, and a script value rendered escaped."""
    print('--- B0. blog fields through the real form')
    m1 = user('member1')
    form = m1.get(f'{B}/create')
    form_ok = form['status'] == 200 and 'id="contentForm"' in form['body']
    match = re.search(r'name="post_hash" value="([^"]+)"', form['body']) if form_ok else None
    key = post_key(form['body']) if form_ok else ''
    if not form_ok or not match or not key:
        diag = describe_http_failure('GET', f'{B}/create', form, extra=f'post_key={"present" if key else "missing"}')
        ok(False, 'blog create form loads with contentForm and post key' + f' [{diag}]')
        _blog_b0_blocked('create form failed')
        return
    post_hash = match.group(1)
    cat = option_id('blog', 'Tutorials')

    attempts = iter(range(1, 1000))

    def values(subject, **changes):
        # every attempt has its own post hash, as a form does
        data = {'subject': subject, 'message': f'Body of {subject}', 'category': cat, 'post_hash': f'{post_hash[:24]}{next(attempts):03d}',
                'my_post_key': key, 'submit': 'Post', 'summary': 'A short summary', 'tags': 'news, release',
                'cover_image': 'https://example.com/cover.png', 'reading_time': '4', 'series': 'Building a forum',
                'series_part': '2', 'meta_description': 'Describes the post', 'source_url': 'https://example.org/original'}
        data.update(changes)
        return data

    create_response = m1.post(f'{B}/create', values('Full blog post'))
    e = entry('blog', 'subject', 'Full blog post')
    created = e is not None
    ok(created, 'blog post with every field created through the form'
       + ('' if created else f' [{describe_http_failure("POST", f"{B}/create", create_response, expect_row=False, extra=f"category={cat}")}]'))
    if not created:
        _blog_b0_blocked('initial blog create POST failed')
        return
    if e is not None:
        row = q(f"select summary, tags, cover_image, reading_time, series, series_part, meta_description, source_url, category "
                f"from mybb_myshowcase_data{sid('blog')} where entry_id={e['entry_id']}")
        ok(row and [str(v) for v in row[0]] == ['A short summary', 'news, release', 'https://example.com/cover.png', '4',
                                                'Building a forum', '2', 'Describes the post', 'https://example.org/original', str(cat)],
           f'every blog field stored as entered {row[:1]}')
        page = m1.get(f"{B}/view/{e['public_id']}/{e['entry_slug_custom'] or 'x'}")
        ok('Describes the post' in page['body'] and 'Building a forum' in page['body'] and 'https://example.org/original' in page['body'],
           'entry page shows the page description, the series and the original source')
        main = m1.get(f'{B}/')
        ok('A short summary' in main['body'] and 'Describes the post' not in main['body'],
           'list shows the summary and not the page description')

    refused = {
        'cover image not http(s)': {'cover_image': 'javascript:alert(1)'},
        'reading time above 999': {'reading_time': '1000'},
        'reading time zero': {'reading_time': '0'},
        'series part not a number': {'series_part': 'abc'},
        'summary above 300 characters': {'summary': 'x' * 301},
        'page description above 160 characters': {'meta_description': 'y' * 161},
        'original source not http(s)': {'source_url': 'ftp://example.org/file'},
        'category missing': {'category': ''},
    }
    for label, changes in refused.items():
        subject = 'Refused: ' + label
        r = m1.post(f'{B}/create', values(subject, **changes))
        refused_ok = entry('blog', 'subject', subject) is None and not no_permission(r)
        ok(refused_ok, f'blog: {label} is refused, nothing stored'
           + ('' if refused_ok else f' [{describe_http_failure("POST", f"{B}/create", r)}]'))
        if label == 'cover image not http(s)':
            label_ok = refused_ok and ('Cover image' in r['body'] or 'cover image' in r['body'].lower())
            ok(label_ok, 'the refusal names the field with a readable message'
               + ('' if label_ok else f' [http={r["status"]}; field_label_missing]'))

    m1.post(f'{B}/create', values('Escaped post', summary='<script>alert(1)</script>'))
    e2 = entry('blog', 'subject', 'Escaped post')
    if e2 is not None:
        page = m1.get(f"{B}/view/{e2['public_id']}/{e2['entry_slug_custom'] or 'x'}")
        ok('<script>alert(1)</script>' not in page['body'] and '&lt;script&gt;alert(1)&lt;/script&gt;' in page['body'],
           'a script in the summary is rendered escaped')


def run(acp):
    setup(acp)
    # The checks of this suite read the links of the forum features in the path form (showcase.php/<id>/...), as they were
    # written. The Links option's choice of form is checked by url_mode.py (decisions D268, D269), so the showcases of this run
    # keep the path form (mode 0) and their expectations are unchanged.
    CTX.execute("update mybb_myshowcase_config set url_mode=0")
    fix('grants')  # rebuilds the config cache, so the forum side reads the mode the showcases now have
    try:
        import select2_users
        select2_users.run(ok, q, one, sid, MEDIA, CTX.url, acp)
    except Exception as exc:
        ok(False, f'select2_users HTTP probes aborted: {type(exc).__name__}: {exc}')
    blog_fields()
    defaults(acp)
    field_deletion(acp)
    e1, e2 = security()
    moderation(e1)
    search(e1)
    j = attachments()
    edit_form(j)
    main_list()
    template_set()
    try:
        import template_packages
        template_packages.run(acp)
    except Exception as exc:
        ok(False, f'TP template-package HTTP checks aborted: {type(exc).__name__}: {exc}')
    deletion(e2)
    logs()
    try:
        import releases
        releases.run(ok, q, one, sid, MEDIA, CTX.url, acp)
    except Exception as exc:
        ok(False, f'releases HTTP probes aborted: {type(exc).__name__}: {exc}')
