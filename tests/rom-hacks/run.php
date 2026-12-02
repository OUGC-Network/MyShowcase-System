<?php
/**
 * ROM hacks demo driver. Usage (from worktree root):
 *   php tests/rom-hacks/run.php <scratch_dir> [mybb_source_tree]
 *
 * Builds or reuses scratch_dir/board_sqlite, imports JSON + entries, seeds releases, asserts HTML/DB.
 */
declare(strict_types=1);

$repo = dirname(__DIR__, 2);
$scratch = rtrim((string)($argv[1] ?? getenv('MYSHOWCASE_SCRATCH') ?: ''), '/');
$mybb = (string)($argv[2] ?? getenv('MYBB_SOURCE') ?: '');

if ($scratch === '') {
    fwrite(STDERR, "Usage: php tests/rom-hacks/run.php <scratch_dir> [mybb_source]\n");
    exit(2);
}

$passes = 0;
$failures = 0;
$ok = static function (bool $cond, string $name) use (&$passes, &$failures): void {
  if ($cond) {
    ++$passes;
    echo "PASS {$name}\n";
  } else {
    ++$failures;
    echo "FAIL {$name}\n";
  }
};

$board = $scratch . '/board_sqlite';
if (!is_dir($board . '/inc')) {
    if ($mybb === '' || !is_dir($mybb)) {
        fwrite(STDERR, "Scratch board missing; pass MyBB 1.9 source as second argument.\n");
        exit(2);
    }
    $cmd = 'python3 ' . escapeshellarg($repo . '/tests/rom-hacks/install_scratch.py') . ' '
        . escapeshellarg($scratch) . ' ' . escapeshellarg($mybb);
    passthru($cmd, $bootCode);
    $ok($bootCode === 0 && is_dir($board . '/inc'), 'scratch board created');
    if ($bootCode !== 0) {
      exit(1);
    }
}

$users = json_decode((string)file_get_contents($scratch . '/users.json'), true) ?: [];
$baseUrl = (string)($users['url'] ?? getenv('MYSHOWCASE_BOARD_URL') ?: 'http://127.0.0.1:18160');
$adminUser = (string)($users['user'] ?? 'admin');
$adminPass = (string)($users['admin'] ?? '');

$upload = $repo . '/Upload';
$syncDir = static function (string $src, string $dst): void {
    if (!is_dir($src)) {
        return;
    }
    if (is_link($dst) || is_dir($dst)) {
        passthru('rm -rf ' . escapeshellarg($dst));
    }
    passthru('cp -R ' . escapeshellarg($src) . ' ' . escapeshellarg($dst), $code);
    if ($code !== 0) {
        throw new RuntimeException("deploy copy failed for {$src}");
    }
};
$syncDir($upload . '/inc/plugins/myshowcase', $board . '/inc/plugins/myshowcase');
$syncDir($upload . '/admin/modules/myshowcase', $board . '/admin/modules/myshowcase');
foreach (['showcase.php', 'inc/tasks/myshowcase.php', 'jscripts', 'images'] as $rel) {
    $src = $upload . '/' . $rel;
    $dst = $board . '/' . $rel;
    if (is_file($src)) {
        copy($src, $dst);
    } elseif (is_dir($src)) {
        $syncDir($src, $dst);
    }
}

$postKey = '';
$acpRequest = static function (string $method, string $path, ?array $data, string &$cookieJar) use ($baseUrl, &$postKey): string {
    $url = $baseUrl . $path;
    $ch = curl_init($url);
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_COOKIEJAR => $cookieJar, CURLOPT_COOKIEFILE => $cookieJar];
    if (strtoupper($method) === 'POST' && $data !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = http_build_query($data);
    }
    curl_setopt_array($ch, $opts);
    $body = (string)curl_exec($ch);
    if (preg_match('/my_post_key["\' ]*(?:value=|=)["\']?([0-9a-f]{32})/', $body, $m)
        || preg_match('/var my_post_key = "([0-9a-f]{32})"/', $body, $m)) {
        $postKey = $m[1];
    }
    return $body;
};

$jar = tempnam(sys_get_temp_dir(), 'rhj');
@unlink($jar);
$acpRequest('POST', '/admin/index.php', ['username' => $adminUser, 'password' => $adminPass, 'do' => 'login'], $jar);
$acpRequest('GET', '/admin/index.php?module=home-dashboard', null, $jar);
$adm = '/admin/index.php?module=myshowcase-json_sync';
$acpRequest('POST', $adm, ['action' => 'run', 'mode' => 'create', 'type' => 'collection', 'file' => 'collections/rom_hacks.json', 'my_post_key' => $postKey], $jar);
$acpRequest('POST', $adm, ['action' => 'run', 'mode' => 'create', 'type' => 'showcase', 'file' => 'showcases/rom_hacks.json', 'name' => 'ROM hacks', 'route_identifier' => 'roms', 'my_post_key' => $postKey], $jar);
$collections = (int)(new SQLite3($board . '/inc/board.db'))->querySingle('select count(*) from mybb_myshowcase_collections');
$showcases = (int)(new SQLite3($board . '/inc/board.db'))->querySingle('select count(*) from mybb_myshowcase_config');
$ok($collections >= 1 && $showcases >= 1, 'ACP JSON sync created collection and showcase');

$fixture = $repo . '/tests/rom-hacks/board_fixture.php';
$fixtureEnv = ['MYSHOWCASE_REPO_ROOT' => $repo];
$runFixture = static function (array $args) use ($board, $fixture, $fixtureEnv): array {
    $cmd = array_merge(['php', $fixture], $args);
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $board, $fixtureEnv);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    $lines = array_values(array_filter(explode("\n", trim($out))));
    return json_decode(end($lines) ?: '{}', true) ?: [];
};

$runFixture(['board-ready']);
$runFixture(['apply-is-curated-policy']);
$runFixture(['enable-external-import']);
$import = $runFixture(['import-entries', $repo . '/tests/fixtures/rom-hacks/entries.xml', 'roms']);
$ok(($import['imported'] ?? 0) === 3 && ($import['status'] ?? '') === 'completed', 'entries XML imported (3 rows)'
    . (isset($import['entry_failures']) && $import['entry_failures'] ? ' failures=' . json_encode($import['entry_failures']) : ''));

putenv('MYSHOWCASE_BOARD_ROOT=' . $board);
$seedProc = proc_open(['php', $repo . '/tests/fixtures/rom-hacks/seed_releases.php', $board], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $board);
$seedOut = stream_get_contents($pipes[1]);
fclose($pipes[1]);
fclose($pipes[2]);
$seedCode = proc_close($seedProc);
$seed = json_decode(trim($seedOut) ?: '{}', true) ?: [];
$ok($seedCode === 0 && ($seed['releases_created'] ?? 0) === 4, 'seed_releases created 4 releases');

$route = 'roms';
$httpGet = static function (string $suffix) use ($baseUrl, $route): string {
    $suffix = ltrim($suffix, '/');
    $url = $baseUrl . '/showcase.php/' . $route . '/' . $suffix;

    return (string)@file_get_contents($url);
};
$legacy = (string)@file_get_contents($baseUrl . '/showcase.php/romhacks/');
$ok(!str_contains($legacy, 'Pokémon Cinder'), 'route romhacks is not an alias for roms');
$list = $httpGet('');
$ok(str_contains($list, 'Pokémon Cinder'), 'main list renders and shows Cinder');
$ok(str_contains($list, 'Pokémon Hollowlight') && str_contains($list, 'Pokémon Nexus Redux'), 'main list shows all three hacks');
$ok(str_contains($list, '1.2.0'), 'card shows current_version for Cinder');

$cinderView = $httpGet(entryViewPath($board, $route, 'Pokémon Cinder'));
$ok(str_contains($cinderView, 'entry-releases') && str_contains($cinderView, '1.2.0') && str_contains($cinderView, '1.0.0'), 'Cinder versions tab shows 1.2.0 and archived 1.0.0');

$hollowView = $httpGet(entryViewPath($board, $route, 'Pokémon Hollowlight'));
$ok(str_contains($hollowView, '0.9.4b') && substr_count(strtolower($hollowView), 'firered') >= 2, 'Hollowlight shows one release with two revision targets');

$ok(str_contains($list, 'No longer updated') || str_contains($list, 'is_archived'), 'Nexus archived state visible on list');

$tagSnippet = 'traditional';
$posTrad = strpos($list, 'traditional') ?: strpos($list, 'Traditional');
$posStory = strpos($list, 'story') ?: strpos($list, 'Story');
if ($posTrad !== false && $posStory !== false) {
  $ok($posTrad < $posStory, 'Cinder tags_category order traditional before story on list');
} else {
  $ok(false, 'Cinder tags visible on list for order check');
}

$dbPath = $board . '/inc/board.db';
$cdb = new SQLite3($dbPath);
$sid = (int)$cdb->querySingle("select showcase_id from mybb_myshowcase_config where route_identifier='roms'");
$collectionId = (int)$cdb->querySingle("select collection_id from mybb_myshowcase_config where route_identifier='roms'");
$flags = (string)$cdb->querySingle("select feature_flags from mybb_myshowcase_collections where collection_id={$collectionId}");
$flagsJ = json_decode($flags, true) ?: [];
$ok($flagsJ['releases_require_output_sha1'] === false && $flagsJ['releases_enabled'] === true, 'collection feature_flags match shipped defaults');

$shipped = json_decode((string)file_get_contents($upload . '/inc/plugins/myshowcase/imports/JSON/collections/rom_hacks.json'), true);
$ok(count($shipped['fields'] ?? []) === 41, 'rom_hacks collection has 41 fields');
$shippedContributors = null;
$shippedCuratedFill = null;
foreach ($shipped['fields'] ?? [] as $fieldRow) {
    if (($fieldRow['field_key'] ?? '') === 'contributors') {
        $shippedContributors = $fieldRow;
    }
    if (($fieldRow['field_key'] ?? '') === 'is_curated') {
        $shippedCuratedFill = $fieldRow['allowed_groups_fill'] ?? null;
    }
}
$ok(
    is_array($shippedContributors)
    && ($shippedContributors['html_type'] ?? '') === 'select2_users'
    && (int)($shippedContributors['allow_multiple_values'] ?? 0) === 1
    && (int)($shippedContributors['display_order'] ?? 0) === 29,
    'shipped contributors field is multi select2_users at display_order 29'
);
$ok($shippedCuratedFill === 'all', 'shipped JSON documents is_curated allowed_groups_fill all');
$ok((string)$cdb->querySingle("select allowed_groups_fill from mybb_myshowcase_fields where field_key='is_curated'") === '3,4', 'board is_curated fill groups 3,4 after test policy step');

$curatedStored = (string)$cdb->querySingle("select is_curated from mybb_myshowcase_data{$sid} where subject='Pokémon Hollowlight'");
$ok($curatedStored !== '' && $curatedStored !== '0', 'Hollowlight is_curated DB value set');

$ok(str_contains($list, 'Staff pick'), 'Hollowlight card shows staff pick on list');
$ok(
    substr_count($list, 'class="thread__image"') >= 3 && substr_count($list, 'route=thumbnail/') >= 3,
    'each hack card has thread__image thumbnail from screenshots'
);
$ok(
    str_contains($cinderView, 'field--screenshots') && str_contains($cinderView, 'route=attachment/'),
    'Cinder entry view renders screenshots field attachment'
);
$ok(str_contains($cinderView, 'field--contributors'), 'Cinder entry view includes contributors field block');
$ok(!str_contains($cinderView, 'field--contributors') || !preg_match('/field--contributors[\s\S]{0,400}undefined/i', $cinderView), 'Cinder contributors field renders without JS artifacts');

$nexusView = $httpGet(entryViewPath($board, $route, 'Pokémon Nexus Redux'));
$ok((str_contains($cinderView, 'A little') || str_contains($cinderView, 'Some')) && str_contains($cinderView, 'AI-assisted early drafts'), 'Cinder entry AI disclosure');
$ok(!str_contains($hollowView, 'A little') && !str_contains($hollowView, 'Some') && !str_contains($hollowView, 'Most') && !str_contains($hollowView, 'All'), 'Hollowlight entry AI levels stay at None');
$ok(str_contains($nexusView, 'All') && str_contains($nexusView, 'Nearly all art'), 'Nexus Redux entry AI disclosure');

@unlink($jar);
echo "\n{$passes} passed, {$failures} failed\n";
exit($failures > 0 ? 1 : 0);

function entryViewPath(string $board, string $route, string $subject): string
{
    $db = new SQLite3($board . '/inc/board.db');
    $sid = (int)$db->querySingle("select showcase_id from mybb_myshowcase_config where route_identifier='" . SQLite3::escapeString($route) . "'");
    $subj = SQLite3::escapeString($subject);
    $q = $db->query("select public_id, entry_slug_custom from mybb_myshowcase_data{$sid} where subject='{$subj}' limit 1");
    $row = $q->fetchArray(SQLITE3_ASSOC) ?: [];
    $pid = (string)($row['public_id'] ?? '');
    $slug = (string)($row['entry_slug_custom'] ?? 'entry');

    return 'view/' . rawurlencode($pid) . '/' . rawurlencode($slug);
}