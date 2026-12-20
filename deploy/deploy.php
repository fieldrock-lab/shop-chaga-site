<?php
/*
 * shop-chaga.com 自動化スクリプト（Xserver の cron で1時間ごとに実行）
 *
 * 1) サイトの自動反映
 *    GitHub (fieldrock-lab/shop-chaga-site) の main ブランチの site/ フォルダを、
 *    このファイルの1つ上の階層にある public_html へ上書きコピーします。
 *    - サーバー上のファイルは消しません（上書きと追加だけ）。
 *    - .php などのプログラムのファイルは public_html に置きません。
 *    - 中身が変わるファイルは、上書きする前に deploy/backup/ に控えを取ります。
 *
 * 2) このスクリプト自身の更新
 *    リポジトリの deploy/deploy.php が新しくなっていたら、文法チェックに通ったときだけ置き換えます。
 *
 * 3) Search Console の数字の取得（週1回）
 *    deploy/ にある読み取り専用の鍵（*.json）で Search Console の数字を取り、
 *    非公開リポジトリ fieldrock-lab/shop-chaga-seo-data に保存します（github_token.txt を使用）。
 *
 * ブラウザからは動きません（cron 専用）。
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
date_default_timezone_set('Asia/Tokyo');

$REPO      = 'fieldrock-lab/shop-chaga-site';
$BRANCH    = 'main';
$DATA_REPO = 'fieldrock-lab/shop-chaga-seo-data';
$BASE      = __DIR__;                          // .../shop-chaga.com/deploy
$TARGET    = dirname(__DIR__) . '/public_html'; // .../shop-chaga.com/public_html
$STATE     = $BASE . '/last_sha.txt';
$LOG       = $BASE . '/deploy.log';
$LOCK      = $BASE . '/deploy.lock';
$BACKUPDIR = $BASE . '/backup';
$TOKENFILE = $BASE . '/token.txt';             // サイトのリポジトリを非公開にした場合だけ置く（読み取り用）
$DATA_TOKENFILE = $BASE . '/github_token.txt'; // データ保存用（shop-chaga-seo-data への書き込みだけ）
$GSC_OK    = $BASE . '/gsc_last_ok.txt';
$GSC_TRY   = $BASE . '/gsc_last_try.txt';
$MIN_FILES = 100;                              // これより少ないときは異常とみなして止める
$KEEP_BACKUPS = 10;
$BLOCKED_EXT = ['php','php3','php4','php5','php7','php8','phtml','phar','cgi','pl','py','sh','exe'];

function logmsg($m) {
    global $LOG;
    file_put_contents($LOG, date('Y-m-d H:i:s') . ' ' . $m . "\n", FILE_APPEND);
    if (@filesize($LOG) > 500000) {
        $lines = file($LOG);
        file_put_contents($LOG, implode('', array_slice($lines, -2000)));
    }
}

// GET（200以外は例外）
function http_get($url, $token = null, $saveTo = null) {
    $ch = curl_init($url);
    $headers = ['User-Agent: shop-chaga-deploy'];
    if ($token) { $headers[] = 'Authorization: Bearer ' . $token; }
    curl_setopt_array($ch, [
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_TIMEOUT        => 300,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $fh = null;
    if ($saveTo) { $fh = fopen($saveTo, 'wb'); curl_setopt($ch, CURLOPT_FILE, $fh); }
    else { curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); }
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($fh) { fclose($fh); }
    if ($code !== 200) { throw new Exception("HTTP $code $err ($url)"); }
    return $saveTo ? true : $body;
}

// 汎用リクエスト（[コード, 本文] を返す）
function http_req($method, $url, $headers = [], $body = null) {
    $ch = curl_init($url);
    $headers[] = 'User-Agent: shop-chaga-deploy';
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_TIMEOUT        => 120,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    if ($body !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, $body); }
    $res  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($res === false) { throw new Exception("通信エラー $err ($url)"); }
    return [$code, $res];
}

function b64url($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

/* ---------- 1) サイトの自動反映 ---------- */
function deploy_site() {
    global $REPO, $BRANCH, $BASE, $TARGET, $STATE, $BACKUPDIR, $TOKENFILE, $MIN_FILES, $KEEP_BACKUPS, $BLOCKED_EXT;
    if (!is_dir($TARGET)) { throw new Exception("public_html が見つかりません: $TARGET"); }
    $token = is_file($TOKENFILE) ? trim(file_get_contents($TOKENFILE)) : null;

    if ($token) {
        $json = json_decode(http_get("https://api.github.com/repos/$REPO/commits/$BRANCH", $token), true);
        $sha = isset($json['sha']) ? $json['sha'] : '';
    } else {
        $refs = http_get("https://github.com/$REPO.git/info/refs?service=git-upload-pack");
        $sha = '';
        if (preg_match('/([0-9a-f]{40}) refs\/heads\/' . preg_quote($BRANCH, '/') . '\b/', $refs, $m)) { $sha = $m[1]; }
    }
    if (!preg_match('/^[0-9a-f]{40}$/', $sha)) { throw new Exception('最新のコミット番号が取れませんでした'); }

    $last = is_file($STATE) ? trim(file_get_contents($STATE)) : '';
    if ($sha === $last) { return; } // 変更なし

    $zipPath = $BASE . '/download.zip';
    try {
        if ($token) { http_get("https://api.github.com/repos/$REPO/zipball/$sha", $token, $zipPath); }
        else        { http_get("https://codeload.github.com/$REPO/zip/$sha", null, $zipPath); }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) { throw new Exception('ZIP を開けませんでした'); }

        $files = [];
        $selfIdx = null;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            $parts = explode('/', $name, 2);
            if (count($parts) < 2) continue;
            $rel = $parts[1];
            if ($rel === 'deploy/deploy.php') { $selfIdx = $i; continue; }
            if (strpos($rel, 'site/') !== 0) continue;
            $rel = substr($rel, 5);
            if ($rel === '' || substr($rel, -1) === '/') continue;
            if (strpos($rel, '..') !== false || $rel[0] === '/' || strpos($rel, "\\") !== false) continue;
            if (strpos($rel, '.well-known/') === 0) continue;
            $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
            if (in_array($ext, $BLOCKED_EXT, true)) { logmsg("受け取りを拒否: $rel"); continue; }
            $files[$rel] = $i;
        }
        if (count($files) < $MIN_FILES) {
            throw new Exception('ファイル数が少なすぎるため中止しました (' . count($files) . ' 件)');
        }

        $stamp = date('Ymd-His') . '-' . substr($sha, 0, 7);
        $changed = 0; $added = 0;
        foreach ($files as $rel => $idx) {
            $data = $zip->getFromIndex($idx);
            if ($data === false) { throw new Exception("読み出し失敗: $rel"); }
            $dest = $TARGET . '/' . $rel;
            if (is_file($dest)) {
                if (md5_file($dest) === md5($data)) continue;
                $bk = "$BACKUPDIR/$stamp/$rel";
                if (!is_dir(dirname($bk))) mkdir(dirname($bk), 0755, true);
                copy($dest, $bk);
                $changed++;
            } else {
                $added++;
            }
            if (!is_dir(dirname($dest))) mkdir(dirname($dest), 0755, true);
            $tmp = $dest . '.deploy-tmp';
            if (file_put_contents($tmp, $data) === false || !rename($tmp, $dest)) {
                @unlink($tmp);
                throw new Exception("書き込み失敗: $rel");
            }
            chmod($dest, 0604);
        }

        // 2) このスクリプト自身の更新
        if ($selfIdx !== null) {
            $new = $zip->getFromIndex($selfIdx);
            if ($new !== false && md5($new) !== md5_file(__FILE__)) {
                $tmp = $BASE . '/deploy.php.new';
                file_put_contents($tmp, $new);
                $out = []; $rc = 1;
                @exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($tmp) . ' 2>&1', $out, $rc);
                if ($rc === 0) {
                    if (!is_dir("$BACKUPDIR/scripts")) mkdir("$BACKUPDIR/scripts", 0755, true);
                    copy(__FILE__, "$BACKUPDIR/scripts/deploy.php.$stamp");
                    rename($tmp, __FILE__);
                    chmod(__FILE__, 0604);
                    logmsg('自動化スクリプトを新しくしました');
                } else {
                    @unlink($tmp);
                    logmsg('自動化スクリプトの更新を見送りました（文法チェック不合格）');
                }
            }
        }
        $zip->close();

        file_put_contents($STATE, $sha);
        logmsg("反映しました " . substr($sha, 0, 7) . " 変更 $changed 件・追加 $added 件");

        $dirs = glob("$BACKUPDIR/*", GLOB_ONLYDIR) ?: [];
        sort($dirs);
        while (count($dirs) > $KEEP_BACKUPS) {
            $old = array_shift($dirs);
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($old, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) { $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname()); }
            rmdir($old);
        }
    } finally {
        if (is_file($zipPath)) @unlink($zipPath);
    }
}

/* ---------- 3) Search Console の数字の取得 ---------- */
function gsc_access_token($key) {
    $now = time();
    $header = b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $claim  = b64url(json_encode([
        'iss'   => $key['client_email'],
        'scope' => 'https://www.googleapis.com/auth/webmasters.readonly',
        'aud'   => 'https://oauth2.googleapis.com/token',
        'iat'   => $now,
        'exp'   => $now + 3600,
    ]));
    $sig = '';
    if (!openssl_sign("$header.$claim", $sig, $key['private_key'], OPENSSL_ALGO_SHA256)) {
        throw new Exception('鍵で署名できませんでした');
    }
    $jwt = "$header.$claim." . b64url($sig);
    list($code, $res) = http_req('POST', 'https://oauth2.googleapis.com/token',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt]));
    $j = json_decode($res, true);
    if ($code !== 200 || empty($j['access_token'])) { throw new Exception("Googleの認証に失敗 HTTP $code " . substr($res, 0, 200)); }
    return $j['access_token'];
}

function gsc_oauth_token($o) {
    list($code, $res) = http_req('POST', 'https://oauth2.googleapis.com/token',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['grant_type' => 'refresh_token', 'refresh_token' => $o['refresh_token'],
                          'client_id' => $o['client_id'], 'client_secret' => $o['client_secret']]));
    $j = json_decode($res, true);
    if ($code !== 200 || empty($j['access_token'])) { throw new Exception("Googleの認証に失敗 HTTP $code " . substr($res, 0, 200)); }
    return $j['access_token'];
}

function gsc_query($at, $site, $body) {
    $url = 'https://searchconsole.googleapis.com/webmasters/v3/sites/' . rawurlencode($site) . '/searchAnalytics/query';
    list($code, $res) = http_req('POST', $url, ['Authorization: Bearer ' . $at, 'Content-Type: application/json'], json_encode($body));
    if ($code !== 200) { throw new Exception("Search Console 取得失敗 HTTP $code " . substr($res, 0, 300)); }
    $j = json_decode($res, true);
    return isset($j['rows']) ? $j['rows'] : [];
}

function rows_csv($rows, $dimNames) {
    $fh = fopen('php://temp', 'r+');
    fputcsv($fh, array_merge($dimNames, ['clicks', 'impressions', 'ctr', 'position']));
    foreach ($rows as $r) {
        fputcsv($fh, array_merge($r['keys'], [$r['clicks'], $r['impressions'], round($r['ctr'], 4), round($r['position'], 1)]));
    }
    rewind($fh);
    return stream_get_contents($fh);
}

function gh_put($token, $repo, $path, $content, $message) {
    $url = "https://api.github.com/repos/$repo/contents/" . str_replace('%2F', '/', rawurlencode($path));
    $h = ['Authorization: Bearer ' . $token, 'Accept: application/vnd.github+json'];
    list($code, $res) = http_req('GET', $url, $h);
    $body = ['message' => $message, 'content' => base64_encode($content)];
    if ($code === 200) { $j = json_decode($res, true); if (!empty($j['sha'])) $body['sha'] = $j['sha']; }
    list($code, $res) = http_req('PUT', $url, array_merge($h, ['Content-Type: application/json']), json_encode($body));
    if ($code !== 200 && $code !== 201) { throw new Exception("GitHubへの保存に失敗 HTTP $code ($path) " . substr($res, 0, 200)); }
}

function gsc_run() {
    global $BASE, $DATA_REPO, $DATA_TOKENFILE, $GSC_OK, $GSC_TRY;
    // 許可（OAuth）か鍵（サービスアカウント）と、合言葉がそろっていなければ何もしない
    $oauth = null;
    if (is_file("$BASE/gsc_oauth.json")) {
        $o = json_decode(@file_get_contents("$BASE/gsc_oauth.json"), true);
        if (!empty($o['refresh_token'])) $oauth = $o;
    }
    $key = null;
    if (!$oauth) {
        foreach (glob("$BASE/*.json") ?: [] as $f) {
            $j = json_decode(@file_get_contents($f), true);
            if (is_array($j) && isset($j['type']) && $j['type'] === 'service_account') { $key = $j; break; }
        }
    }
    if ((!$oauth && !$key) || !is_file($DATA_TOKENFILE)) return;
    $ghToken = trim(file_get_contents($DATA_TOKENFILE));
    if ($ghToken === '') return;

    // 取りに行くサイト（保存先フォルダ・最後に成功した時刻のファイル）
    $targets = [
        ['match' => 'shop-chaga.com', 'dir' => '',            'ok' => $GSC_OK,              'try' => $GSC_TRY],
        ['match' => 'quiz-oukan.jp',  'dir' => 'quiz-oukan/', 'ok' => "$BASE/gsc_quiz_ok.txt", 'try' => "$BASE/gsc_quiz_try.txt"],
    ];
    $force = is_file("$BASE/gsc_now.txt");
    $due = [];
    foreach ($targets as $t) {
        $lastOk  = is_file($t['ok'])  ? (int)trim(file_get_contents($t['ok']))  : 0;
        $lastTry = is_file($t['try']) ? (int)trim(file_get_contents($t['try'])) : 0;
        // 週1回（成功から6日半）。失敗したときは6時間あけて再挑戦（まだ一度も成功していなければ毎時）。
        if ($force || (time() - $lastOk >= 6.5 * 86400 && time() - $lastTry >= ($lastOk ? 6 * 3600 : 3000))) $due[] = $t;
    }
    if (!$due) return false;
    if ($force) @unlink("$BASE/gsc_now.txt");

    $at = $oauth ? gsc_oauth_token($oauth) : gsc_access_token($key);
    list($code, $res) = http_req('GET', 'https://searchconsole.googleapis.com/webmasters/v3/sites', ['Authorization: Bearer ' . $at]);
    $j = json_decode($res, true);
    $entries = isset($j['siteEntry']) ? $j['siteEntry'] : [];

    $saved = false; $errors = [];
    foreach ($due as $t) {
        file_put_contents($t['try'], (string)time());
        $site = null;
        foreach ($entries as $e) { if (strpos($e['siteUrl'], $t['match']) !== false) { $site = $e['siteUrl']; break; } }
        if (!$site) {
            $names = [];
            foreach ($entries as $e) { $names[] = $e['siteUrl'] . '(' . $e['permissionLevel'] . ')'; }
            $who = $oauth ? 'OAuth' : ('サービスアカウント ' . $key['client_email']);
            $errors[] = "{$t['match']} が見つかりません。方式=$who HTTP=$code 見えるサイト=[" . implode(', ', $names) . ']';
            continue;
        }
        try {
            // データは2〜3日遅れて確定するので、3日前までの28日間
            $end   = date('Y-m-d', strtotime('-3 days'));
            $start = date('Y-m-d', strtotime('-30 days'));
            $base  = ['startDate' => $start, 'endDate' => $end, 'rowLimit' => 1000];
            $q  = gsc_query($at, $site, $base + ['dimensions' => ['query']]);
            $p  = gsc_query($at, $site, $base + ['dimensions' => ['page']]);
            $qp = gsc_query($at, $site, $base + ['dimensions' => ['query', 'page']]);
            $d  = gsc_query($at, $site, ['startDate' => date('Y-m-d', strtotime('-93 days')), 'endDate' => $end, 'dimensions' => ['date'], 'rowLimit' => 1000]);
            $sum = ['site' => $site, 'start' => $start, 'end' => $end, 'clicks' => 0, 'impressions' => 0, 'queries' => count($q), 'generated' => date('c')];
            foreach ($q as $r) { $sum['clicks'] += $r['clicks']; $sum['impressions'] += $r['impressions']; }
            $day = date('Y-m-d');
            $msg = "Search Console {$t['match']} $start〜$end";
            $files = [
                'queries.csv'     => rows_csv($q,  ['query']),
                'pages.csv'       => rows_csv($p,  ['page']),
                'query_pages.csv' => rows_csv($qp, ['query', 'page']),
                'daily.csv'       => rows_csv($d,  ['date']),
                'summary.json'    => json_encode($sum, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
            ];
            foreach ($files as $name => $content) {
                gh_put($ghToken, $DATA_REPO, "{$t['dir']}weekly/$day/$name", $content, $msg);
                gh_put($ghToken, $DATA_REPO, "{$t['dir']}latest/$name", $content, $msg);
            }
            file_put_contents($t['ok'], (string)time());
            logmsg("Search Console {$t['match']} を保存しました（$start〜$end、検索語 " . count($q) . " 件）");
            $saved = true;
        } catch (Exception $e) {
            $errors[] = "{$t['match']}: " . $e->getMessage();
        }
    }
    if ($errors) { throw new Exception(implode(' / ', $errors)); }
    return $saved;
}

// 状況をClaudeが外から確認できるように、短い状態だけを公開フォルダに書く（秘密の文字は消してから）
function status_write($msg) {
    global $TARGET, $LOG;
    $msg = preg_replace('/(github_pat_|ghp_|ya29\.|1\/\/)[A-Za-z0-9_\-\.\/]+/', '[伏せ字]', $msg);
    $tail = is_file($LOG) ? implode('', array_slice(file($LOG), -8)) : '';
    $tail = preg_replace('/(github_pat_|ghp_|ya29\.|1\/\/)[A-Za-z0-9_\-\.\/]+/', '[伏せ字]', $tail);
    $body = date('Y-m-d H:i:s') . " $msg\n---\n$tail";
    @file_put_contents("$TARGET/deploy-status.txt", $body);
    @file_put_contents("$TARGET/zz-status-7f3a.html", '<!doctype html><meta charset="utf-8"><meta name="robots" content="noindex,nofollow"><pre>' . htmlspecialchars($body) . '</pre>');
    // データ保存用の保管場所にも書く（合言葉が使えるとき）
    global $DATA_TOKENFILE, $DATA_REPO;
    if (is_file($DATA_TOKENFILE)) {
        $t = trim(file_get_contents($DATA_TOKENFILE));
        if ($t !== '') { try { gh_put($t, $DATA_REPO, 'status/status.txt', $body, 'status'); } catch (Exception $e) { @file_put_contents("$TARGET/zz-status-7f3a.html", '<p>GitHub: ' . htmlspecialchars($e->getMessage()) . '</p>', FILE_APPEND); } }
    }
}

/* ---------- 実行 ---------- */
$lockFh = fopen($LOCK, 'c');
if (!$lockFh || !flock($lockFh, LOCK_EX | LOCK_NB)) { exit(0); }
try {
    try { deploy_site(); } catch (Exception $e) { logmsg('エラー: ' . $e->getMessage()); }
    try { if (gsc_run()) status_write('Search Console OK'); }
    catch (Exception $e) { logmsg('Search Console: ' . $e->getMessage()); status_write('Search Console: ' . $e->getMessage()); }
} finally {
    flock($lockFh, LOCK_UN);
}
