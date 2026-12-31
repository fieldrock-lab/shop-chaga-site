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

/* ---------- 4) Googleアナリティクスの数字の取得（サイト全体のアクセス数） ---------- */
$GA_MEASUREMENT = 'G-SNF1DCJEBV';

// 許可がまだなら、1回だけ使う許可ページ（ga-auth.php）を公開フォルダに置き、その場所を状態ファイルに書く
function ga_auth_install() {
    global $BASE, $TARGET;
    if (is_file("$BASE/ga_oauth.json") || is_file("$TARGET/ga-auth.php")) return null;
    if (!glob("$BASE/client_secret*.json")) return null;
    $key = bin2hex(random_bytes(16));
    file_put_contents("$BASE/ga_auth_key.txt", $key);
    $page = <<<'PAGE'
<?php
// アナリティクスとSearch Consoleの読み取り許可を1回だけもらうページ（使い終わると自動で消えます）
$KEY = '__KEY__';
$DEPLOY = dirname(__DIR__) . '/deploy';
$REDIRECT = 'https://shop-chaga.com/ga-auth.php';
$SCOPE = 'https://www.googleapis.com/auth/analytics.readonly https://www.googleapis.com/auth/webmasters.readonly';
header('Content-Type: text/html; charset=UTF-8');
header('X-Robots-Tag: noindex, nofollow');
function page($m) { echo '<!doctype html><meta charset="utf-8"><meta name="robots" content="noindex"><body style="font-family:sans-serif;max-width:640px;margin:40px auto;font-size:18px;line-height:1.7">' . $m . '</body>'; exit; }
$given = isset($_GET['k']) ? $_GET['k'] : (isset($_GET['state']) ? $_GET['state'] : '');
if (!hash_equals($KEY, (string)$given)) { http_response_code(404); exit; }
$client = null;
foreach (glob("$DEPLOY/client_secret*.json") ?: [] as $f) { $j = json_decode(@file_get_contents($f), true); if (isset($j['web']['client_id'])) { $client = $j['web']; break; } }
if (!$client) page('鍵のファイルが見つかりません。');
if (isset($_GET['error'])) page('許可されませんでした（' . htmlspecialchars($_GET['error']) . '）。もう一度このページを開いてやり直してください。');
if (!isset($_GET['code'])) {
    header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query(['client_id' => $client['client_id'], 'redirect_uri' => $REDIRECT, 'response_type' => 'code', 'scope' => $SCOPE, 'access_type' => 'offline', 'prompt' => 'consent', 'state' => $KEY]));
    exit;
}
$ch = curl_init('https://oauth2.googleapis.com/token');
curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => http_build_query(['code' => $_GET['code'], 'client_id' => $client['client_id'], 'client_secret' => $client['client_secret'], 'redirect_uri' => $REDIRECT, 'grant_type' => 'authorization_code'])]);
$res = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
$j = json_decode($res, true);
if ($code !== 200 || empty($j['refresh_token'])) page('うまく受け取れませんでした（HTTP ' . (int)$code . '）。この画面をClaudeに見せてください。');
if (strpos((string)(isset($j['scope']) ? $j['scope'] : ''), 'analytics') === false) page('アナリティクスの許可にチェックが入っていませんでした。もう一度このページを開き、すべての項目にチェックを入れて許可してください。');
$save = ['client_id' => $client['client_id'], 'client_secret' => $client['client_secret'], 'refresh_token' => $j['refresh_token'], 'scope' => $j['scope'], 'created' => date('c')];
file_put_contents("$DEPLOY/ga_oauth.json", json_encode($save, JSON_PRETTY_PRINT)); chmod("$DEPLOY/ga_oauth.json", 0600);
@file_put_contents("$DEPLOY/ga_now.txt", '1');
@unlink(__FILE__);
page('<h2>完了しました</h2><p>アクセス数を読み取る許可を受け取りました。このページは自動で消えました。次の毎時30分に、1回目の数字の取得が自動で行われます。このタブは閉じてかまいません。</p>');
PAGE;
    file_put_contents("$TARGET/ga-auth.php", str_replace('__KEY__', $key, $page));
    return "https://shop-chaga.com/ga-auth.php?k=$key";
}

function ga_api($at, $method, $url, $body = null) {
    $h = ['Authorization: Bearer ' . $at];
    if ($body !== null) $h[] = 'Content-Type: application/json';
    list($code, $res) = http_req($method, $url, $h, $body === null ? null : json_encode($body));
    if ($code !== 200) throw new Exception("アナリティクス取得失敗 HTTP $code " . substr($res, 0, 300));
    return json_decode($res, true);
}

function ga_csv($rep) {
    $fh = fopen('php://temp', 'r+');
    $head = [];
    foreach ((isset($rep['dimensionHeaders']) ? $rep['dimensionHeaders'] : []) as $d) $head[] = $d['name'];
    foreach ((isset($rep['metricHeaders']) ? $rep['metricHeaders'] : []) as $m) $head[] = $m['name'];
    fputcsv($fh, $head);
    foreach ((isset($rep['rows']) ? $rep['rows'] : []) as $r) {
        $line = [];
        foreach ($r['dimensionValues'] as $v) $line[] = $v['value'];
        foreach ($r['metricValues'] as $v) $line[] = $v['value'];
        fputcsv($fh, $line);
    }
    rewind($fh);
    return stream_get_contents($fh);
}

function ga_run() {
    global $BASE, $DATA_REPO, $DATA_TOKENFILE, $GA_MEASUREMENT;
    if (!is_file("$BASE/ga_oauth.json") || !is_file($DATA_TOKENFILE)) return false;
    $o = json_decode(@file_get_contents("$BASE/ga_oauth.json"), true);
    if (empty($o['refresh_token'])) return false;
    $ghToken = trim(file_get_contents($DATA_TOKENFILE));
    if ($ghToken === '') return false;
    $okF = "$BASE/ga_last_ok.txt"; $tryF = "$BASE/ga_last_try.txt";
    $lastOk  = is_file($okF)  ? (int)trim(file_get_contents($okF))  : 0;
    $lastTry = is_file($tryF) ? (int)trim(file_get_contents($tryF)) : 0;
    $force = is_file("$BASE/ga_now.txt");
    if (!$force && !(time() - $lastOk >= 6.5 * 86400 && time() - $lastTry >= ($lastOk ? 6 * 3600 : 3000))) return false;
    if ($force) @unlink("$BASE/ga_now.txt");
    file_put_contents($tryF, (string)time());

    $at = gsc_oauth_token($o);
    // サイトの計測番号（G-…）に合うプロパティを探す（見つかったら覚えておく）
    $prop = is_file("$BASE/ga_property.txt") ? trim(file_get_contents("$BASE/ga_property.txt")) : '';
    if ($prop === '') {
        $sum = ga_api($at, 'GET', 'https://analyticsadmin.googleapis.com/v1beta/accountSummaries?pageSize=200');
        $seen = [];
        foreach ((isset($sum['accountSummaries']) ? $sum['accountSummaries'] : []) as $a) {
            foreach ((isset($a['propertySummaries']) ? $a['propertySummaries'] : []) as $p) {
                $seen[] = $p['property'] . '(' . (isset($p['displayName']) ? $p['displayName'] : '') . ')';
                $ds = ga_api($at, 'GET', 'https://analyticsadmin.googleapis.com/v1beta/' . $p['property'] . '/dataStreams');
                foreach ((isset($ds['dataStreams']) ? $ds['dataStreams'] : []) as $st) {
                    if (isset($st['webStreamData']['measurementId']) && $st['webStreamData']['measurementId'] === $GA_MEASUREMENT) { $prop = $p['property']; break 3; }
                }
            }
        }
        if ($prop === '') throw new Exception("$GA_MEASUREMENT のプロパティが見つかりません。見えるプロパティ=[" . implode(', ', $seen) . ']');
        file_put_contents("$BASE/ga_property.txt", $prop);
    }
    $run = function ($body) use ($at, $prop) { return ga_api($at, 'POST', "https://analyticsdata.googleapis.com/v1beta/$prop:runReport", $body); };
    $r28 = [['startDate' => '28daysAgo', 'endDate' => 'yesterday']];
    $daily    = $run(['dateRanges' => [['startDate' => '93daysAgo', 'endDate' => 'yesterday']], 'dimensions' => [['name' => 'date']], 'metrics' => [['name' => 'activeUsers'], ['name' => 'sessions'], ['name' => 'screenPageViews']], 'orderBys' => [['dimension' => ['dimensionName' => 'date']]], 'limit' => 1000]);
    $channels = $run(['dateRanges' => $r28, 'dimensions' => [['name' => 'sessionDefaultChannelGroup']], 'metrics' => [['name' => 'sessions'], ['name' => 'activeUsers']], 'limit' => 50]);
    $sources  = $run(['dateRanges' => $r28, 'dimensions' => [['name' => 'sessionSource'], ['name' => 'sessionMedium']], 'metrics' => [['name' => 'sessions']], 'orderBys' => [['metric' => ['metricName' => 'sessions'], 'desc' => true]], 'limit' => 50]);
    $pages    = $run(['dateRanges' => $r28, 'dimensions' => [['name' => 'pagePath']], 'metrics' => [['name' => 'screenPageViews'], ['name' => 'activeUsers']], 'orderBys' => [['metric' => ['metricName' => 'screenPageViews'], 'desc' => true]], 'limit' => 100]);
    $total    = $run(['dateRanges' => $r28, 'metrics' => [['name' => 'activeUsers'], ['name' => 'sessions'], ['name' => 'screenPageViews']]]);
    $t = isset($total['rows'][0]['metricValues']) ? $total['rows'][0]['metricValues'] : [];
    $summary = ['property' => $prop, 'range' => '28daysAgo〜yesterday', 'activeUsers' => isset($t[0]) ? (int)$t[0]['value'] : 0, 'sessions' => isset($t[1]) ? (int)$t[1]['value'] : 0, 'pageViews' => isset($t[2]) ? (int)$t[2]['value'] : 0, 'generated' => date('c')];
    $files = ['daily.csv' => ga_csv($daily), 'channels.csv' => ga_csv($channels), 'sources.csv' => ga_csv($sources), 'pages.csv' => ga_csv($pages), 'summary.json' => json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)];
    $day = date('Y-m-d');
    foreach ($files as $name => $content) {
        gh_put($ghToken, $DATA_REPO, "ga/weekly/$day/$name", $content, "Analytics $day");
        gh_put($ghToken, $DATA_REPO, "ga/latest/$name", $content, "Analytics $day");
    }
    file_put_contents($okF, (string)time());
    logmsg("アナリティクスを保存しました（28日間 訪問者 {$summary['activeUsers']}・ページ表示 {$summary['pageViews']}）");
    return true;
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
    try {
        $u = ga_auth_install();
        if ($u) {
            // 合言葉つきの場所は公開フォルダに書かず、非公開のデータ保管場所にだけ書く
            $t = is_file($DATA_TOKENFILE) ? trim(file_get_contents($DATA_TOKENFILE)) : '';
            if ($t !== '') gh_put($t, $DATA_REPO, 'status/ga-auth-url.txt', $u . "\n", 'ga auth url');
            logmsg('アナリティクスの許可ページを置きました');
            status_write('アナリティクスの許可ページを置きました');
        }
    }
    catch (Exception $e) { logmsg('許可ページ: ' . $e->getMessage()); }
    try { if (ga_run()) status_write('Analytics OK'); }
    catch (Exception $e) { logmsg('アナリティクス: ' . $e->getMessage()); status_write('アナリティクス: ' . $e->getMessage()); }
} finally {
    flock($lockFh, LOCK_UN);
}
