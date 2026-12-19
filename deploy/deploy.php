<?php
/*
 * shop-chaga.com 自動反映スクリプト（Xserver の cron で1時間ごとに実行）
 *
 * GitHub (fieldrock-lab/shop-chaga-site) の main ブランチの site/ フォルダを、
 * このファイルの1つ上の階層にある public_html へ上書きコピーします。
 *
 * 安全のための決まり:
 *  - サーバー上のファイルは消しません（上書きと追加だけ）。
 *  - .php などのプログラムのファイルは受け取りません。
 *  - 中身が変わるファイルは、上書きする前に deploy/backup/ に控えを取ります。
 *  - 新しい変更がないときは何もしません。
 *  - ブラウザからは動きません（cron 専用）。
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
date_default_timezone_set('Asia/Tokyo');

$REPO      = 'fieldrock-lab/shop-chaga-site';
$BRANCH    = 'main';
$BASE      = __DIR__;                          // .../shop-chaga.com/deploy
$TARGET    = dirname(__DIR__) . '/public_html'; // .../shop-chaga.com/public_html
$STATE     = $BASE . '/last_sha.txt';
$LOG       = $BASE . '/deploy.log';
$LOCK      = $BASE . '/deploy.lock';
$BACKUPDIR = $BASE . '/backup';
$TOKENFILE = $BASE . '/token.txt';             // 非公開リポジトリにする場合だけ置く（読み取り専用トークン）
$MIN_FILES = 100;                              // これより少ないときは異常とみなして止める
$KEEP_BACKUPS = 10;
$BLOCKED_EXT = ['php','php3','php4','php5','php7','php8','phtml','phar','cgi','pl','py','sh','exe'];

function logmsg($m) {
    global $LOG;
    file_put_contents($LOG, date('Y-m-d H:i:s') . ' ' . $m . "\n", FILE_APPEND);
    // ログが大きくなりすぎないように
    if (@filesize($LOG) > 500000) {
        $lines = file($LOG);
        file_put_contents($LOG, implode('', array_slice($lines, -2000)));
    }
}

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

// 二重起動を防ぐ
$lockFh = fopen($LOCK, 'c');
if (!$lockFh || !flock($lockFh, LOCK_EX | LOCK_NB)) { exit(0); }

$zipPath = $BASE . '/download.zip';
try {
    if (!is_dir($TARGET)) { throw new Exception("public_html が見つかりません: $TARGET"); }
    $token = is_file($TOKENFILE) ? trim(file_get_contents($TOKENFILE)) : null;

    // 1) 最新のコミット番号を調べる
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
    if ($sha === $last) { exit(0); } // 変更なし

    // 2) その時点の中身をまとめてダウンロード
    if ($token) {
        http_get("https://api.github.com/repos/$REPO/zipball/$sha", $token, $zipPath);
    } else {
        http_get("https://codeload.github.com/$REPO/zip/$sha", null, $zipPath);
    }

    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) { throw new Exception('ZIP を開けませんでした'); }

    // 3) site/ の中身だけを拾い出す
    $files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        $parts = explode('/', $name, 2);             // 先頭のフォルダ名を外す
        if (count($parts) < 2) continue;
        $rel = $parts[1];
        if (strpos($rel, 'site/') !== 0) continue;
        $rel = substr($rel, 5);
        if ($rel === '' || substr($rel, -1) === '/') continue;           // フォルダ
        if (strpos($rel, '..') !== false || $rel[0] === '/' || strpos($rel, "\\") !== false) continue;
        if (strpos($rel, '.well-known/') === 0) continue;
        $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
        if (in_array($ext, $BLOCKED_EXT, true)) { logmsg("受け取りを拒否: $rel"); continue; }
        $files[$rel] = $i;
    }
    if (count($files) < $MIN_FILES) {
        throw new Exception('ファイル数が少なすぎるため中止しました (' . count($files) . ' 件)');
    }

    // 4) 変わったファイルだけ、控えを取ってから上書き
    $stamp = date('Ymd-His') . '-' . substr($sha, 0, 7);
    $changed = 0; $added = 0;
    foreach ($files as $rel => $idx) {
        $data = $zip->getFromIndex($idx);
        if ($data === false) { throw new Exception("読み出し失敗: $rel"); }
        $dest = $TARGET . '/' . $rel;
        if (is_file($dest)) {
            if (md5_file($dest) === md5($data)) continue;  // 同じなら何もしない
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
    $zip->close();

    file_put_contents($STATE, $sha);
    logmsg("反映しました " . substr($sha, 0, 7) . " 変更 $changed 件・追加 $added 件");

    // 5) 古い控えを整理（新しい10回分を残す）
    $dirs = glob("$BACKUPDIR/*", GLOB_ONLYDIR) ?: [];
    sort($dirs);
    while (count($dirs) > $KEEP_BACKUPS) {
        $old = array_shift($dirs);
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($old, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) { $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname()); }
        rmdir($old);
    }
} catch (Exception $e) {
    logmsg('エラー: ' . $e->getMessage());
} finally {
    if (is_file($zipPath)) @unlink($zipPath);
    flock($lockFh, LOCK_UN);
}
