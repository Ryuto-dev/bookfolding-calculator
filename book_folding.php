<?php
// ============================================================
//  ブックフォールディング計算ツール  (single-file PHP)
//  必要: PHP 8.0+, GD ライブラリ (php-gd)
// ============================================================
session_start();

// ---------- デフォルト設定 ----------
$defaults = [
    'pageCount'     => 200,
    'pageHeightMm'  => 200,
    'topMarginMm'   => 10,
    'bottomMarginMm'=> 10,
    'threshold'     => 128,
    'orientation'   => 'landscape',
    'multiSegment'  => false,
];

$cfg     = $defaults;
$results = null;
$preview = null;   // base64 data URI
$error   = null;
$imgInfo = null;

// ---------- GD チェック ----------
if (!function_exists('imagecreatefromstring')) {
    $error = 'GDライブラリが有効になっていません。php.ini で extension=gd を有効にしてください。';
}

// ---------- CSV ダウンロード ----------
if (!$error && isset($_GET['action']) && $_GET['action'] === 'csv' && isset($_SESSION['results'])) {
    $rows        = $_SESSION['results'];
    $multiSeg    = $_SESSION['multiSegment'] ?? false;
    $header      = $multiSeg
        ? "ページ,セグメント,上から(mm),下まで(mm),幅(mm)"
        : "ページ,上から(mm),下まで(mm),幅(mm)";
    $lines = [$header];
    foreach ($rows as $r) {
        if (empty($r['segments'])) {
            $lines[] = $multiSeg ? "{$r['page']},—,—,—,—" : "{$r['page']},—,—,—";
        } else {
            foreach ($r['segments'] as $i => $seg) {
                $w   = number_format($seg['to'] - $seg['from'], 1);
                $frm = number_format($seg['from'], 1);
                $to  = number_format($seg['to'], 1);
                $n   = $i + 1;
                $lines[] = $multiSeg
                    ? "{$r['page']},{$n},{$frm},{$to},{$w}"
                    : "{$r['page']},{$frm},{$to},{$w}";
            }
        }
    }
    $csv = "\xEF\xBB\xBF" . implode("\r\n", $lines);  // UTF-8 BOM for Excel
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="book_folding.csv"');
    header('Content-Length: ' . strlen($csv));
    echo $csv;
    exit;
}

// ---------- 画像処理 ----------
if (!$error && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['image'])) {

    // 設定読み込み
    $cfg = [
        'pageCount'      => max(1,   (int)  ($_POST['pageCount']      ?? 200)),
        'pageHeightMm'   => max(1,   (float)($_POST['pageHeightMm']   ?? 200)),
        'topMarginMm'    => max(0,   (float)($_POST['topMarginMm']    ?? 10)),
        'bottomMarginMm' => max(0,   (float)($_POST['bottomMarginMm'] ?? 10)),
        'threshold'      => max(1, min(254, (int)($_POST['threshold'] ?? 128))),
        'orientation'    => in_array($_POST['orientation'] ?? '', ['landscape','portrait'])
                                ? $_POST['orientation'] : 'landscape',
        'multiSegment'   => isset($_POST['multiSegment']),
    ];

    $file = $_FILES['image'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        $error = 'ファイルのアップロードに失敗しました (error code ' . $file['error'] . ')';
    } else {
        $data = file_get_contents($file['tmp_name']);
        $img  = @imagecreatefromstring($data);
        if (!$img) {
            $error = '画像の読み込みに失敗しました。PNG/JPEG/GIF/WebP に対応しています。';
        } else {
            $W = imagesx($img);
            $H = imagesy($img);
            $imgInfo = ['w' => $W, 'h' => $H, 'name' => htmlspecialchars($file['name'])];

            // --- プレビュー生成（2値化） ---
            $MAX   = 320;
            $scale = min(1.0, $MAX / max($W, $H));
            $pw    = (int)round($W * $scale);
            $ph    = (int)round($H * $scale);
            $prev  = imagecreatetruecolor($pw, $ph);
            imagecopyresampled($prev, $img, 0,0, 0,0, $pw,$ph, $W,$H);
            $thr   = $cfg['threshold'];
            for ($y = 0; $y < $ph; $y++) {
                for ($x = 0; $x < $pw; $x++) {
                    $rgb = imagecolorat($prev, $x, $y);
                    $r   = ($rgb >> 16) & 0xFF;
                    $g   = ($rgb >>  8) & 0xFF;
                    $b   =  $rgb        & 0xFF;
                    $bright = $r * 0.299 + $g * 0.587 + $b * 0.114;
                    $v   = ($bright < $thr) ? 0 : 255;
                    imagesetpixel($prev, $x, $y, imagecolorallocate($prev, $v, $v, $v));
                }
            }
            ob_start();
            imagepng($prev);
            $pngData = ob_get_clean();
            $preview = 'data:image/png;base64,' . base64_encode($pngData);
            imagedestroy($prev);

            // --- 折り曲げデータ計算 ---
            $results = calculateFolds($img, $W, $H, $cfg);
            imagedestroy($img);

            // セッションに保存（CSV ダウンロード用）
            $_SESSION['results']      = $results;
            $_SESSION['multiSegment'] = $cfg['multiSegment'];
        }
    }
}

// ============================================================
//  計算ロジック
// ============================================================
function calculateFolds($img, int $W, int $H, array $cfg): array {
    $pageCount      = $cfg['pageCount'];
    $topMarginMm    = $cfg['topMarginMm'];
    $bottomMarginMm = $cfg['bottomMarginMm'];
    $pageHeightMm   = $cfg['pageHeightMm'];
    $threshold      = $cfg['threshold'];
    $orientation    = $cfg['orientation'];
    $multiSegment   = $cfg['multiSegment'];
    $usable         = $pageHeightMm - $topMarginMm - $bottomMarginMm;

    $rows = [];
    for ($p = 0; $p < $pageCount; $p++) {
        $segments = [];

        if ($orientation === 'landscape') {
            $col     = (int)round($p / max(1, $pageCount - 1) * ($W - 1));
            $inBlack = false;
            $start   = -1;
            for ($y = 0; $y < $H; $y++) {
                $isBlack = pixelBright($img, $col, $y) < $threshold;
                if ($isBlack && !$inBlack) { $start = $y; $inBlack = true; }
                elseif (!$isBlack && $inBlack) {
                    $segments[] = [$start, $y - 1];
                    $inBlack    = false;
                    if (!$multiSegment) break;
                }
            }
            if ($inBlack) $segments[] = [$start, $H - 1];
            $rows[] = ['page' => $p + 1, 'segments' => segsToMm($segments, $H, $usable, $topMarginMm)];

        } else {
            $row     = (int)round($p / max(1, $pageCount - 1) * ($H - 1));
            $inBlack = false;
            $start   = -1;
            for ($x = 0; $x < $W; $x++) {
                $isBlack = pixelBright($img, $x, $row) < $threshold;
                if ($isBlack && !$inBlack) { $start = $x; $inBlack = true; }
                elseif (!$isBlack && $inBlack) {
                    $segments[] = [$start, $x - 1];
                    $inBlack    = false;
                    if (!$multiSegment) break;
                }
            }
            if ($inBlack) $segments[] = [$start, $W - 1];
            $rows[] = ['page' => $p + 1, 'segments' => segsToMm($segments, $W, $usable, $topMarginMm)];
        }
    }
    return $rows;
}

function pixelBright($img, int $x, int $y): float {
    $rgb = imagecolorat($img, $x, $y);
    $r   = ($rgb >> 16) & 0xFF;
    $g   = ($rgb >>  8) & 0xFF;
    $b   =  $rgb        & 0xFF;
    return $r * 0.299 + $g * 0.587 + $b * 0.114;
}

function segsToMm(array $segs, int $total, float $usable, float $margin): array {
    return array_map(fn($s) => [
        'from' => $margin + ($s[0] / $total) * $usable,
        'to'   => $margin + ($s[1] / $total) * $usable,
    ], $segs);
}

// ============================================================
//  ページネーション
// ============================================================
$currentPage  = max(1, (int)($_GET['p'] ?? 1));
$perPage      = 50;
$totalRows    = $results ? count($results) : 0;
$totalPages   = $results ? (int)ceil($totalRows / $perPage) : 1;
$currentPage  = min($currentPage, max(1, $totalPages));
$visibleRows  = $results ? array_slice($results, ($currentPage - 1) * $perPage, $perPage) : [];

$withFold  = $results ? count(array_filter($results, fn($r) => !empty($r['segments']))) : 0;
$noFold    = $results ? $totalRows - $withFold : 0;
$allSegs   = $results ? array_merge(...array_map(fn($r) => $r['segments'], $results)) : [];
$avgWidth  = count($allSegs) ? array_sum(array_map(fn($s) => $s['to'] - $s['from'], $allSegs)) / count($allSegs) : 0;

// POST後のURLにページ番号を持たせるためのベースURL
$baseUrl  = strtok($_SERVER['REQUEST_URI'], '?');
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ブックフォールディング 計算ツール</title>
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
body{font-family:'Hiragino Sans','Meiryo',system-ui,sans-serif;background:#f5f4f0;color:#1a1a1a;min-height:100vh;padding:2rem 1rem}
.wrap{max-width:860px;margin:0 auto}
h1{font-size:1.4rem;font-weight:600;margin-bottom:1.5rem;letter-spacing:.02em}
h1 span{font-size:.85rem;font-weight:400;color:#666;margin-left:.5rem}
.card{background:#fff;border:1px solid #e0ddd6;border-radius:10px;padding:1.25rem 1.5rem;margin-bottom:1rem}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:1rem}
@media(max-width:600px){.grid2{grid-template-columns:1fr}}
.drop-zone{border:2px dashed #ccc;border-radius:8px;padding:2rem;text-align:center;cursor:pointer;transition:border-color .2s;background:#fafaf8}
.drop-zone:hover,.drop-zone.drag{border-color:#666}
.drop-zone input[type=file]{display:none}
.drop-zone p{color:#888;font-size:.9rem;margin-top:.5rem}
.drop-zone strong{font-size:1rem;color:#444}
.preview-box{border:1px solid #e0ddd6;border-radius:8px;overflow:hidden;background:#f5f4f0;min-height:160px;display:flex;align-items:center;justify-content:center}
.preview-box img{max-width:100%;max-height:280px;display:block}
.preview-box .ph{color:#aaa;font-size:.85rem}
.settings{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:.75rem}
label.field{display:flex;flex-direction:column;gap:.3rem}
label.field span{font-size:.78rem;color:#666}
label.field input[type=range]{width:100%;accent-color:#444}
.row-num{display:flex;gap:.5rem;align-items:center}
.row-num input[type=number]{width:64px;padding:3px 6px;border:1px solid #ccc;border-radius:5px;font-size:.85rem}
.row-check{display:flex;align-items:center;gap:.5rem;font-size:.88rem;color:#555;margin-top:.25rem}
select{padding:4px 8px;border:1px solid #ccc;border-radius:5px;font-size:.85rem}
.btn-primary{display:block;width:100%;padding:.75rem;background:#1a1a1a;color:#fff;border:none;border-radius:8px;font-size:1rem;cursor:pointer;font-family:inherit;letter-spacing:.03em;transition:background .15s}
.btn-primary:hover{background:#333}
.btn-primary:disabled{background:#aaa;cursor:not-allowed}
.error-box{background:#fff0f0;border:1px solid #f0c0c0;border-radius:8px;padding:.75rem 1rem;color:#c00;font-size:.88rem;margin-bottom:1rem}
.stats{display:grid;grid-template-columns:repeat(4,1fr);gap:.75rem;margin-bottom:1rem}
@media(max-width:500px){.stats{grid-template-columns:repeat(2,1fr)}}
.stat{background:#f5f4f0;border-radius:8px;padding:.65rem .85rem}
.stat-l{font-size:.72rem;color:#888;margin-bottom:.25rem}
.stat-v{font-size:1.25rem;font-weight:600}
.toolbar{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:.5rem;margin-bottom:.5rem}
.btn-csv{padding:.45rem 1rem;background:#fff;border:1px solid #ccc;border-radius:6px;font-size:.85rem;cursor:pointer;text-decoration:none;color:#1a1a1a;display:inline-flex;align-items:center;gap:.35rem;font-family:inherit;transition:background .15s}
.btn-csv:hover{background:#f0ede6}
.pager{display:flex;align-items:center;gap:.4rem;font-size:.85rem}
.pager a,.pager span.cur{padding:.3rem .65rem;border:1px solid #ccc;border-radius:5px;text-decoration:none;color:#333}
.pager a:hover{background:#f0ede6}
.pager span.cur{background:#1a1a1a;color:#fff;border-color:#1a1a1a}
.pager span.disabled{padding:.3rem .65rem;border:1px solid #e0ddd6;border-radius:5px;color:#bbb}
table{width:100%;border-collapse:collapse;font-size:.85rem}
table th{background:#f5f4f0;font-weight:600;font-size:.78rem;color:#666;padding:.55rem .85rem;text-align:left;border-bottom:1px solid #e0ddd6}
table th.r{text-align:right}
table td{padding:.5rem .85rem;border-bottom:1px solid #f0ede6}
table td.r{text-align:right;font-variant-numeric:tabular-nums;font-family:'Courier New',monospace}
table tr.no-fold td{color:#bbb}
table tr:last-child td{border-bottom:none}
table tr:hover td{background:#fafaf8}
.note{font-size:.75rem;color:#aaa;margin-top:1.25rem;line-height:1.7}
</style>
</head>
<body>
<div class="wrap">
  <h1>ブックフォールディング 計算ツール <span>powered by PHP + GD</span></h1>

  <?php if ($error): ?>
  <div class="error-box">⚠ <?= $error ?></div>
  <?php endif; ?>

  <form method="post" enctype="multipart/form-data" id="mainForm">

    <div class="card grid2" style="margin-bottom:1rem">
      <!-- アップロードゾーン -->
      <div class="drop-zone" id="dropZone" onclick="document.getElementById('imgInput').click()">
        <input type="file" name="image" id="imgInput" accept="image/*" onchange="previewLocal(this)">
        <strong id="dropLabel">
          <?= $imgInfo ? htmlspecialchars($imgInfo['name']) : '📁 画像をドロップ or クリック' ?>
        </strong>
        <p id="dropSub">
          <?= $imgInfo ? $imgInfo['w'] . ' × ' . $imgInfo['h'] . ' px' : 'PNG / JPEG / GIF / WebP' ?>
        </p>
      </div>

      <!-- プレビュー -->
      <div class="preview-box" id="previewBox">
        <?php if ($preview): ?>
          <img src="<?= $preview ?>" alt="2値化プレビュー" id="previewImg">
        <?php else: ?>
          <span class="ph" id="previewPh">プレビュー（2値化後）</span>
          <img src="" alt="" id="previewImg" style="display:none">
        <?php endif; ?>
      </div>
    </div>

    <!-- 設定パネル -->
    <div class="card">
      <div class="settings">
        <?php
        $fields = [
          ['ページ数',          'pageCount',      'number', 10, 1000, 1],
          ['ページ高さ (mm)',    'pageHeightMm',   'number', 50, 400,  1],
          ['上マージン (mm)',    'topMarginMm',    'number', 0,  50,   0.5],
          ['下マージン (mm)',    'bottomMarginMm', 'number', 0,  50,   0.5],
          ['閾値 (低=暗め)',     'threshold',      'number', 1,  254,  1],
        ];
        foreach ($fields as [$label, $key, , $min, $max, $step]):
          $val = htmlspecialchars($cfg[$key]);
        ?>
        <label class="field">
          <span><?= $label ?></span>
          <div class="row-num">
            <input type="range" min="<?= $min ?>" max="<?= $max ?>" step="<?= $step ?>"
                   value="<?= $val ?>"
                   oninput="this.nextElementSibling.value=this.value">
            <input type="number" name="<?= $key ?>" min="<?= $min ?>" max="<?= $max ?>" step="<?= $step ?>"
                   value="<?= $val ?>"
                   oninput="this.previousElementSibling.value=this.value">
          </div>
        </label>
        <?php endforeach; ?>
      </div>

      <div style="display:flex;flex-wrap:wrap;gap:1.25rem;margin-top:.85rem;align-items:flex-end">
        <label class="field">
          <span>画像の向き</span>
          <select name="orientation">
            <option value="landscape" <?= $cfg['orientation']==='landscape'?'selected':'' ?>>横長（幅=ページ数, 高さ=折り位置）</option>
            <option value="portrait"  <?= $cfg['orientation']==='portrait' ?'selected':'' ?>>縦長（高さ=ページ数, 幅=折り位置）</option>
          </select>
        </label>
        <label class="row-check">
          <input type="checkbox" name="multiSegment" <?= $cfg['multiSegment']?'checked':'' ?>>
          複数セグメント（穴あき文字など）
        </label>
      </div>
    </div>

    <button type="submit" class="btn-primary" <?= $error && !$imgInfo ? 'disabled' : '' ?>>
      折り曲げ数値を計算する
    </button>
  </form>

  <?php if ($results): ?>
  <!-- 統計カード -->
  <div class="stats" style="margin-top:1.5rem">
    <div class="stat"><div class="stat-l">総ページ</div><div class="stat-v"><?= $totalRows ?></div></div>
    <div class="stat"><div class="stat-l">折りあり</div><div class="stat-v"><?= $withFold ?></div></div>
    <div class="stat"><div class="stat-l">折りなし</div><div class="stat-v"><?= $noFold ?></div></div>
    <div class="stat"><div class="stat-l">平均折り幅</div><div class="stat-v"><?= number_format($avgWidth, 1) ?> mm</div></div>
  </div>

  <!-- ツールバー -->
  <?php
  // ページネーション用URL生成
  $qBase = http_build_query(array_filter([
    'p' => null  // プレースホルダー
  ]));
  $makeUrl = fn($pg) => $baseUrl . '?p=' . $pg;
  ?>
  <div class="toolbar">
    <div class="pager">
      <?php if ($currentPage > 1): ?>
        <a href="<?= $makeUrl(1) ?>">«</a>
        <a href="<?= $makeUrl($currentPage - 1) ?>">‹ 前へ</a>
      <?php else: ?>
        <span class="disabled">«</span>
        <span class="disabled">‹ 前へ</span>
      <?php endif; ?>

      <span class="cur"><?= $currentPage ?> / <?= $totalPages ?></span>
      <span style="color:#999;font-size:.8rem">(<?= $totalRows ?>行)</span>

      <?php if ($currentPage < $totalPages): ?>
        <a href="<?= $makeUrl($currentPage + 1) ?>">次へ ›</a>
        <a href="<?= $makeUrl($totalPages) ?>">»</a>
      <?php else: ?>
        <span class="disabled">次へ ›</span>
        <span class="disabled">»</span>
      <?php endif; ?>
    </div>

    <a href="<?= $baseUrl ?>?action=csv" class="btn-csv" download="book_folding.csv">
      ⬇ CSV ダウンロード
    </a>
  </div>

  <!-- 結果テーブル -->
  <div class="card" style="padding:0;overflow:hidden">
    <table>
      <thead>
        <tr>
          <th>ページ</th>
          <?php if ($cfg['multiSegment']): ?><th>区間</th><?php endif; ?>
          <th class="r">折り始め (mm)</th>
          <th class="r">折り終わり (mm)</th>
          <th class="r">折り幅 (mm)</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($visibleRows as $row): ?>
          <?php if (empty($row['segments'])): ?>
            <tr class="no-fold">
              <td><?= $row['page'] ?></td>
              <?php if ($cfg['multiSegment']): ?><td>—</td><?php endif; ?>
              <td class="r" colspan="3" style="text-align:center">折りなし</td>
            </tr>
          <?php else: ?>
            <?php foreach ($row['segments'] as $si => $seg): ?>
              <tr>
                <?php if ($si === 0): ?>
                  <td rowspan="<?= count($row['segments']) ?>"><?= $row['page'] ?></td>
                <?php endif; ?>
                <?php if ($cfg['multiSegment']): ?><td><?= $si + 1 ?></td><?php endif; ?>
                <td class="r"><?= number_format($seg['from'], 1) ?></td>
                <td class="r"><?= number_format($seg['to'],   1) ?></td>
                <td class="r"><strong><?= number_format($seg['to'] - $seg['from'], 1) ?></strong></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <!-- 下のページネーション -->
  <?php if ($totalPages > 1): ?>
  <div class="pager" style="justify-content:center;margin-top:.75rem">
    <?php if ($currentPage > 1): ?>
      <a href="<?= $makeUrl(1) ?>">«</a>
      <a href="<?= $makeUrl($currentPage - 1) ?>">‹ 前へ</a>
    <?php else: ?>
      <span class="disabled">«</span>
      <span class="disabled">‹ 前へ</span>
    <?php endif; ?>

    <span class="cur"><?= $currentPage ?> / <?= $totalPages ?></span>

    <?php if ($currentPage < $totalPages): ?>
      <a href="<?= $makeUrl($currentPage + 1) ?>">次へ ›</a>
      <a href="<?= $makeUrl($totalPages) ?>">»</a>
    <?php else: ?>
      <span class="disabled">次へ ›</span>
      <span class="disabled">»</span>
    <?php endif; ?>
  </div>
  <?php endif; ?>
  <?php endif; ?>

  <p class="note">
    ※ 横長モード：画像の幅がページ数、高さが折り位置（上から下）に対応します。<br>
    ※ GDライブラリ（php-gd）が必要です。PNG・JPEG・GIF・WebP に対応。<br>
    ※ CSVはExcel対応のUTF-8 BOM付きで出力されます。
  </p>
</div>

<script>
// ローカルプレビュー（送信前に画像を表示）
function previewLocal(input) {
  if (!input.files || !input.files[0]) return;
  const file = input.files[0];
  document.getElementById('dropLabel').textContent = file.name;
  document.getElementById('dropSub').textContent   = '';
  const reader = new FileReader();
  reader.onload = e => {
    const img = document.getElementById('previewImg');
    const ph  = document.getElementById('previewPh');
    img.src   = e.target.result;
    img.style.display = 'block';
    if (ph) ph.style.display = 'none';
  };
  reader.readAsDataURL(file);
}

// ドラッグ&ドロップ
const zone = document.getElementById('dropZone');
zone.addEventListener('dragover',  e => { e.preventDefault(); zone.classList.add('drag'); });
zone.addEventListener('dragleave', ()  => zone.classList.remove('drag'));
zone.addEventListener('drop', e => {
  e.preventDefault();
  zone.classList.remove('drag');
  const f = e.dataTransfer.files[0];
  if (f) {
    const inp = document.getElementById('imgInput');
    const dt  = new DataTransfer();
    dt.items.add(f);
    inp.files = dt.files;
    previewLocal(inp);
  }
});
</script>
</body>
</html>
