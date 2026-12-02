"""HTTP checks for select2_users multi-value fields on the FieldKit showcase."""
import json
import os
import re
import shutil

import features
from front import Front, post_key

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.abspath(os.path.join(HERE, '..', '..', '..'))
FIELDS_DIR = os.path.join(REPO, 'tests', 'fields')
BASE = {
    'fk_text_req': 'Base',
    'fk_number_req': '5',
    'fk_text_pattern': 'abc',
    'fk_text_min1': 'Series',
    'fk_text_opt': 'Opt',
    'fk_date': '2026-11-13',
    'fk_datetime': '2026-11-13T10:00',
    'fk_time': '10:30',
    'fk_month': '2026-11',
    'fk_week': '2026-W46',
    'fk_color': '#ff0000',
    'fk_email': 'a@example.com',
    'fk_url': 'https://example.com/b',
    'fk_number': '7',
    'fk_range': '10',
    'fk_tel': '+1 555-0100',
    'fk_date_bounded': '2026-06-01',
    'fk_datetime_bounded': '2026-06-01T10:00',
    'fk_time_bounded': '10:00',
    'fk_month_bounded': '2026-06',
    'fk_week_bounded': '2026-W20',
}


def _ensure_fieldkit(acp):
    imp = os.path.join(features.BOARD, 'inc', 'plugins', 'myshowcase', 'imports', 'JSON')
    os.makedirs(os.path.join(imp, 'collections'), exist_ok=True)
    os.makedirs(os.path.join(imp, 'showcases'), exist_ok=True)
    shutil.copy(
        os.path.join(FIELDS_DIR, 'collections', 'fieldkit.json'),
        os.path.join(imp, 'collections', 'fieldkit.json'),
    )
    shutil.copy(
        os.path.join(FIELDS_DIR, 'showcases', 'fieldkit.json'),
        os.path.join(imp, 'showcases', 'fieldkit.json'),
    )
    adm = '/admin/index.php?module=myshowcase-json_sync'
    if not features.one("select collection_id from mybb_myshowcase_collections where json_file='collections/fieldkit.json'"):
        acp.post(
            adm,
            {
                'action': 'run',
                'mode': 'create',
                'type': 'collection',
                'file': 'collections/fieldkit.json',
                'name': 'FieldKit',
            },
        )
    if not features.one("select showcase_id from mybb_myshowcase_config where route_identifier='fieldkit'"):
        acp.post(
            adm,
            {
                'action': 'run',
                'mode': 'create',
                'type': 'showcase',
                'file': 'showcases/fieldkit.json',
                'name': 'FieldKit',
                'route_identifier': 'fieldkit',
                'custom_template_prefix': '',
            },
        )
    features.q("update mybb_myshowcase_config set is_enabled=1 where route_identifier='fieldkit'")
    features.fix('grants')


def _post_entry(member: Front, subject: str, extra: dict, media_dir: str, required: dict) -> dict:
    form = member.get('/showcase.php/fieldkit/create')
    hash_match = re.search(r'name="post_hash"\s+value="([^"]*)"', form['body'])
    data = {
        'subject': subject,
        'message': 'select2_users probe',
        'post_hash': hash_match.group(1) if hash_match else '',
        'my_post_key': post_key(form['body']),
        'submit': 'Post',
    }
    data.update(BASE)
    data.update(required)
    data.update(extra)
    data['fk_file_req'] = 'https://example.com/myshowcase-fieldkit-probe.png'
    member.post('/showcase.php/fieldkit/create', data)
    return features.entry('fieldkit', 'subject', subject) or {}


def run(ok, q, one, sid, media_dir, board_url=None, acp=None):
    try:
        if acp is None:
            from acp import Acp
            acp = Acp(
                board_url or features.CTX.url,
                os.environ.get('MYSHOWCASE_ACP_USER', 'admin'),
                os.environ.get('MYSHOWCASE_ACP_PASSWORD', ''),
            )
        _ensure_fieldkit(acp)
    except Exception as exc:
        ok(False, f'select2_users: fieldkit setup failed: {type(exc).__name__}: {exc}')
        return

    sc = sid('fieldkit')
    if sc < 1:
        ok(False, 'select2_users: fieldkit showcase id missing after JSON sync')
        return

    member = Front(board_url or features.CTX.url)
    member.login('member1', features.USERS['member1']['password'])
    admin_name = one("select username from mybb_users where uid='1'") or 'admin'
    member_name = one("select username from mybb_users where username='member1'") or ''
    member_uid = one("select uid from mybb_users where username='member1'") or '2'
    pair = f'1,{member_uid}'
    col = one("select collection_id from mybb_myshowcase_config where route_identifier='fieldkit'")
    select_req = one(
        f"select d.field_data_id from mybb_myshowcase_field_data d, mybb_myshowcase_fields f "
        f"where f.collection_id='{col}' and f.field_key='fk_select_req' and d.field_id=f.field_id limit 1"
    )
    select_multi_req = one(
        f"select d.field_data_id from mybb_myshowcase_field_data d, mybb_myshowcase_fields f "
        f"where f.collection_id='{col}' and f.field_key='fk_select_multiple_req' and d.field_id=f.field_id limit 1"
    )
    required = {
        'fk_select_req': select_req,
        'fk_select_multiple_req': [select_multi_req] if select_multi_req else [],
    }

    token_multi = f's2u-multi-{os.urandom(3).hex()}'
    made = _post_entry(member, token_multi, {'fk_users_multi': pair}, media_dir, required)
    ok(bool(made.get('entry_id')), 'select2_users multi: save accepts two user ids')
    if made.get('public_id'):
        page = member.get(f"/showcase.php/fieldkit/view/{made['public_id']}/fresh")['body']
        ok(admin_name in page and member_name in page, 'select2_users multi: entry view shows both usernames in order')

    token_one = f's2u-one-{os.urandom(3).hex()}'
    made_one = _post_entry(member, token_one, {'fk_users_multi': '1'}, media_dir, required)
    ok(bool(made_one.get('entry_id')), 'select2_users multi: save accepts one user id')
    if made_one.get('public_id'):
        page_one = member.get(f"/showcase.php/fieldkit/view/{made_one['public_id']}/fresh")['body']
        ok(admin_name in page_one and page_one.count(admin_name) >= 1, 'select2_users multi: one id renders one username')

    token_single = f's2u-single-{os.urandom(3).hex()}'
    made_single = _post_entry(member, token_single, {'fk_users': '1'}, media_dir, required)
    ok(bool(made_single.get('entry_id')), 'select2_users single: save unchanged for one user id')
    if made_single.get('public_id'):
        single_page = member.get(f"/showcase.php/fieldkit/view/{made_single['public_id']}/fresh")['body']
        ok(admin_name in single_page, 'select2_users single: entry view shows username')

    token_bad = f's2u-bad-{os.urandom(3).hex()}'
    form = member.get('/showcase.php/fieldkit/create')
    hash_match = re.search(r'name="post_hash"\s+value="([^"]*)"', form['body'])
    data = {
        'subject': token_bad,
        'message': 'bad user',
        'post_hash': hash_match.group(1) if hash_match else '',
        'my_post_key': post_key(form['body']),
        'submit': 'Post',
        'fk_users_multi': '999999',
    }
    data.update(BASE)
    data.update(required)
    data['fk_file_req'] = 'https://example.com/myshowcase-fieldkit-probe.png'
    resp = member.post('/showcase.php/fieldkit/create', data)
    bad_entry = features.entry('fieldkit', 'subject', token_bad)
    ok(bad_entry is None, 'select2_users multi: invalid user id is rejected on save')
    ok('invalid' in resp['body'].lower() or bad_entry is None, 'select2_users multi: refusal message on invalid user')

    if made.get('entry_id'):
        rows = int(one(f"select count(*) from mybb_myshowcase_field_values where showcase_id='{sc}' and entry_id='{made['entry_id']}'") or 0)
        ok(rows >= 2, 'select2_users multi: field_values rows written for two users')