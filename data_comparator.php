<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);

$result = null;
$error  = null;
$ocr1   = '';
$ocr2   = '';

function runOcr(string $imgPath): string {
    $out = sys_get_temp_dir() . '/ocr_' . uniqid();
    exec(sprintf('tesseract %s %s --psm 6 2>/dev/null', escapeshellarg($imgPath), escapeshellarg($out)));
    $txt = @file_get_contents($out . '.txt');
    @unlink($out . '.txt');
    return $txt ?: '';
}

function saveUpload(array $file): ?string {
    if ($file['error'] !== UPLOAD_ERR_OK) return null;
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['png','jpg','jpeg','webp','bmp','tiff','tif'], true)) return null;
    $tmp = sys_get_temp_dir() . '/up_' . uniqid() . '.' . $ext;
    return move_uploaded_file($file['tmp_name'], $tmp) ? $tmp : null;
}

function detectDelimiter(string $raw): string {
    $lines = array_slice(array_filter(explode("\n", $raw), fn($l) => trim($l) !== ''), 0, 5);
    $counts = ["\t" => 0, ';' => 0, ',' => 0, '|' => 0];
    foreach ($lines as $line) {
        foreach ($counts as $d => $_) {
            $counts[$d] += substr_count($line, $d);
        }
    }
    arsort($counts);
    return array_key_first($counts);
}

function parseTableData(string $raw): array {
    $rows  = [];
    $delim = detectDelimiter($raw);
    $lines = preg_split('/\r\n|\r|\n/', trim($raw));
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $cells = ($delim === "\t") ? explode("\t", $line) : str_getcsv($line, $delim);
        $rows[] = array_map('trim', $cells);
    }
    return $rows;
}

function normalizeValue(string $v): string {
    return trim(preg_replace('/(?<=\d),(?=\d{3}(?:[^\d]|$))/', '', $v));
}

function compareTables(array $t1, array $t2): array {
    $maxRows = max(count($t1), count($t2));
    $maxCols = 0;
    foreach (array_merge($t1, $t2) as $row) $maxCols = max($maxCols, count($row));
    $r = ['total_cells'=>0,'matched'=>0,'mismatched'=>0,'missing_t1'=>0,'missing_t2'=>0,
          'differences'=>[],'grid'=>[],'max_rows'=>$maxRows,'max_cols'=>$maxCols];
    for ($ri = 0; $ri < $maxRows; $ri++) {
        $row1 = $t1[$ri] ?? null; $row2 = $t2[$ri] ?? null;
        $gridRow = [];
        $cols = max(count($row1 ?? []), count($row2 ?? []));
        for ($ci = 0; $ci < $cols; $ci++) {
            $r['total_cells']++;
            $v1 = isset($row1[$ci]) ? normalizeValue($row1[$ci]) : null;
            $v2 = isset($row2[$ci]) ? normalizeValue($row2[$ci]) : null;
            if ($v1 === null && $v2 !== null) {
                $status = 'missing1'; $r['missing_t1']++;
                $r['differences'][] = ['row'=>$ri+1,'col'=>$ci+1,'table1'=>'(missing)','table2'=>$row2[$ci]];
            } elseif ($v2 === null && $v1 !== null) {
                $status = 'missing2'; $r['missing_t2']++;
                $r['differences'][] = ['row'=>$ri+1,'col'=>$ci+1,'table1'=>$row1[$ci],'table2'=>'(missing)'];
            } elseif ($v1 === $v2) {
                $status = 'match'; $r['matched']++;
            } else {
                $status = 'diff'; $r['mismatched']++;
                $r['differences'][] = ['row'=>$ri+1,'col'=>$ci+1,'table1'=>$row1[$ci]??'','table2'=>$row2[$ci]??''];
            }
            $gridRow[] = ['status'=>$status,'v1'=>$row1[$ci]??'','v2'=>$row2[$ci]??''];
        }
        $r['grid'][] = $gridRow;
    }
    return $r;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $mode = $_POST['mode'] ?? 'csv';
    if ($mode === 'image') {
        $p1 = isset($_FILES['img1']) ? saveUpload($_FILES['img1']) : null;
        $p2 = isset($_FILES['img2']) ? saveUpload($_FILES['img2']) : null;
        if (!$p1 || !$p2) {
            $error = 'Please upload valid image files for both slots.';
        } else {
            $ocr1 = runOcr($p1); $ocr2 = runOcr($p2);
            @unlink($p1); @unlink($p2);
            if (trim($ocr1) === '' || trim($ocr2) === '')
                $error = 'OCR could not extract text from one or both images.';
        }
    } else {
        $ocr1 = $_POST['table1'] ?? '';
        $ocr2 = $_POST['table2'] ?? '';
        if (trim($ocr1) === '' || trim($ocr2) === '')
            $error = 'Please load data into both slots before comparing.';
    }
    if (!$error && trim($ocr1) !== '' && trim($ocr2) !== '') {
        $t1 = parseTableData($ocr1);
        $t2 = parseTableData($ocr2);
        if (empty($t1) || empty($t2)) {
            $error = 'Could not parse table data.';
        } else {
            $result = compareTables($t1, $t2);
            $result['ocr1'] = $ocr1; $result['ocr2'] = $ocr2;
            $result['mode'] = $mode; $result['t1_raw'] = $t1; $result['t2_raw'] = $t2;
        }
    }
}

function colLabel(int $n): string {
    $s = ''; $n++;
    while ($n > 0) { $n--; $s = chr(65 + ($n % 26)) . $s; $n = intdiv($n, 26); }
    return $s;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Data Comparator v7 — Comparator Suite</title>
<style>
:root {
  --bg:#0f1117; --surface:#1a1d27; --surface2:#22263a; --border:#2e3352;
  --accent:#4f7cff; --accent2:#00d4aa; --danger:#ff4d6d; --warn:#ffb347;
  --text:#e8eaf6; --muted:#8892b0;
  --font:'Courier New',monospace; --ui:'Segoe UI',system-ui,sans-serif;
  --csv:#a78bfa;
}
*{box-sizing:border-box;margin:0;padding:0;}
body{background:var(--bg);color:var(--text);font-family:var(--ui);min-height:100vh;}
.page{padding:2rem 1rem 3rem;}
.header{text-align:center;margin-bottom:2.5rem;}
.header h1{font-size:2rem;font-weight:800;background:linear-gradient(135deg,var(--accent),var(--accent2));-webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text;}
.header p{color:var(--muted);margin-top:.5rem;font-size:.95rem;}
.card{background:var(--surface);border:1px solid var(--border);border-radius:14px;padding:1.5rem;margin-bottom:1.5rem;max-width:1400px;margin-left:auto;margin-right:auto;}
.card-title{font-size:.75rem;font-weight:700;text-transform:uppercase;letter-spacing:1.2px;color:var(--accent);margin-bottom:1.2rem;}
.mode-tabs{display:flex;gap:.5rem;margin-bottom:1.4rem;flex-wrap:wrap;}
.mode-tab{background:var(--surface2);border:1px solid var(--border);border-radius:8px;color:var(--muted);padding:.5rem 1.4rem;font-size:.92rem;cursor:pointer;transition:all .2s;font-family:var(--ui);}
.mode-tab:hover,.mode-tab.active{background:var(--accent);color:#fff;border-color:var(--accent);}
.mode-tab.csv-tab:hover,.mode-tab.csv-tab.active{background:var(--csv);border-color:var(--csv);}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:1.3rem;width:100%;}
@media(max-width:700px){.grid2{grid-template-columns:1fr;}}
label{display:block;font-size:.83rem;color:var(--muted);margin-bottom:.38rem;font-weight:500;}
.drop-zone{border:2px dashed var(--border);border-radius:10px;min-height:170px;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:.55rem;cursor:pointer;transition:border-color .2s,background .2s;padding:1rem;text-align:center;position:relative;background:var(--bg);}
.drop-zone:hover,.drop-zone.drag{border-color:var(--accent);background:#191e35;}
.drop-zone .dz-icon{font-size:2.2rem;}
.drop-zone .dz-lbl{color:var(--muted);font-size:.84rem;}
.drop-zone input[type=file]{position:absolute;inset:0;opacity:0;cursor:pointer;width:100%;height:100%;}
.drop-zone .dz-preview{max-width:100%;max-height:130px;border-radius:6px;object-fit:cover;display:none;}
.drop-zone .dz-fname{font-size:.76rem;color:var(--accent2);margin-top:.25rem;}
.csv-dz{border:2px dashed var(--border);border-radius:10px;min-height:180px;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:.5rem;cursor:pointer;transition:all .25s;padding:1.2rem;text-align:center;position:relative;background:var(--bg);width:100%;}
.csv-dz:hover,.csv-dz.drag-over{border-color:var(--csv);background:#1a1530;box-shadow:0 0 0 3px rgba(167,139,250,.15);}
.csv-dz.has-file{border-color:var(--accent2);background:rgba(0,212,170,.05);}
.csv-dz input[type=file]{position:absolute;inset:0;opacity:0;cursor:pointer;width:100%;height:100%;}
.csv-dz .dz-icon{font-size:2.2rem;transition:transform .2s;}
.csv-dz:hover .dz-icon{transform:translateY(-3px);}
.csv-dz-title{font-weight:700;font-size:.95rem;}
.csv-dz-sub{font-size:.78rem;color:var(--muted);line-height:1.5;}
.csv-badge{background:rgba(167,139,250,.15);border:1px solid rgba(167,139,250,.4);color:var(--csv);font-size:.7rem;padding:.15rem .55rem;border-radius:20px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;}
.csv-info{display:none;flex-direction:column;align-items:center;gap:.3rem;width:100%;}
.csv-info.show{display:flex;}
.csv-fname{font-size:.85rem;color:var(--accent2);font-weight:600;word-break:break-all;}
.csv-fmeta{font-size:.72rem;color:var(--muted);}
.csv-clear{background:rgba(255,77,109,.15);border:1px solid rgba(255,77,109,.4);color:var(--danger);font-size:.72rem;padding:.2rem .65rem;border-radius:6px;cursor:pointer;font-family:var(--ui);transition:background .2s;position:relative;z-index:5;}
.csv-clear:hover{background:rgba(255,77,109,.3);}
.csv-prev-wrap{margin-top:.6rem;overflow-x:auto;border-radius:6px;border:1px solid var(--border);max-height:110px;overflow-y:auto;}
.csv-prev-wrap table{border-collapse:collapse;font-family:var(--font);font-size:.65rem;white-space:nowrap;width:100%;}
.csv-prev-wrap th{background:var(--surface2);color:var(--muted);padding:2px 7px;border:1px solid var(--border);}
.csv-prev-wrap td{padding:2px 7px;border:1px solid #1e2235;color:var(--text);}
textarea{width:100%;height:220px;background:var(--bg);border:1px solid var(--border);border-radius:8px;color:var(--text);font-family:var(--font);font-size:.78rem;padding:.75rem;resize:vertical;transition:border-color .2s;line-height:1.55;}
textarea:focus{outline:none;border-color:var(--accent);}
.btn{display:inline-flex;align-items:center;gap:.5rem;background:linear-gradient(135deg,var(--accent),#6a4eff);color:#fff;border:none;border-radius:9px;padding:.75rem 2.2rem;font-size:1rem;font-weight:700;cursor:pointer;transition:opacity .2s,transform .1s;margin-top:1.1rem;}
.btn:hover{opacity:.88;transform:translateY(-1px);}
.error-box{background:#3d1a1a;border:1px solid var(--danger);border-radius:9px;padding:.85rem 1.2rem;color:#ff8fa3;margin-bottom:1rem;max-width:1400px;margin-left:auto;margin-right:auto;}
.stats{display:flex;flex-wrap:wrap;gap:1rem;margin-bottom:1.4rem;}
.stat{flex:1;min-width:120px;background:var(--surface2);border-radius:10px;padding:1rem 1.2rem;border:1px solid var(--border);text-align:center;}
.stat .num{font-size:2rem;font-weight:800;line-height:1;}
.stat .lbl{font-size:.72rem;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;margin-top:.25rem;}
.stat.s-match .num{color:var(--accent2);}
.stat.s-diff .num{color:var(--danger);}
.stat.s-miss .num{color:var(--warn);}
.pct-bar{height:5px;background:var(--border);border-radius:3px;margin-top:.45rem;overflow:hidden;}
.pct-fill{height:100%;border-radius:3px;background:var(--accent2);}
.tabs{display:flex;gap:.5rem;margin-bottom:1rem;border-bottom:1px solid var(--border);flex-wrap:wrap;}
.tab-btn{background:none;border:none;color:var(--muted);font-size:.9rem;padding:.5rem 1.2rem;cursor:pointer;border-bottom:2px solid transparent;margin-bottom:-1px;transition:color .2s,border-color .2s;font-family:var(--ui);}
.tab-btn.active{color:var(--accent);border-bottom-color:var(--accent);}
.tab-panel{display:none;}
.tab-panel.active{display:block;}
.ss-wrap{overflow:auto;border-radius:4px;border:1px solid #c8c8c8;max-height:640px;background:#fff;box-shadow:0 4px 24px rgba(0,0,0,.4);}
table.ss{border-collapse:collapse;font-family:'Segoe UI',system-ui,sans-serif;font-size:.82rem;white-space:nowrap;}
table.ss thead.col-hdr tr th{background:#f2f2f2;color:#444;font-weight:700;font-size:.72rem;padding:4px 10px;border:1px solid #c8c8c8;text-align:center;position:sticky;top:0;z-index:4;user-select:none;letter-spacing:.3px;}
table.ss thead.col-hdr tr th.corner{position:sticky;left:0;z-index:5;width:40px;min-width:40px;}
table.ss tbody tr td{padding:4px 10px;border:1px solid #d0d0d0;color:#1a1a1a;background:#fff;min-width:72px;max-width:200px;overflow:hidden;text-overflow:ellipsis;vertical-align:middle;}
table.ss tbody tr:nth-child(even) td{background:#fafafa;}
table.ss tbody tr td.rn{background:#f2f2f2 !important;color:#888;font-size:.72rem;font-weight:700;text-align:center;border-right:2px solid #bbb;position:sticky;left:0;z-index:2;width:40px;min-width:40px;user-select:none;}
table.ss tbody tr td.rl{font-weight:600;background:#fafafa !important;border-right:2px solid #bbb;position:sticky;left:40px;z-index:2;max-width:180px;}
table.ss tbody tr:nth-child(even) td.rl{background:#f4f4f4 !important;}
table.ss tbody tr td.cm{background:#e6f4ea !important;color:#1a6e3d;}
table.ss tbody tr td.cd{background:#fce8e8 !important;color:#b91c1c;font-weight:700;outline:1px solid #f5a0a0;}
table.ss tbody tr td.ck{background:#fff8e1 !important;color:#92670a;font-style:italic;outline:1px solid #ffd54f;}
.ci{display:flex;flex-direction:column;gap:1px;line-height:1.3;}
.cv1{font-size:.8rem;font-weight:700;}
.cv2{font-size:.67rem;color:#cc4444;text-decoration:line-through;opacity:.9;}
table.ss tbody tr:hover td:not(.rn):not(.rl){filter:brightness(.94);}
.dual-wrap{display:grid;grid-template-columns:1fr 1fr;gap:0;border-radius:6px;overflow:hidden;border:1px solid #c8c8c8;box-shadow:0 4px 24px rgba(0,0,0,.4);}
.dual-pane{overflow:auto;max-height:640px;background:#fff;}
.dual-pane:first-child{border-right:3px solid #333;}
.dual-header{background:#1a1d27;display:grid;grid-template-columns:1fr 1fr;border-radius:6px 6px 0 0;overflow:hidden;border:1px solid var(--border);border-bottom:none;max-width:100%;}
.dual-label{padding:.55rem 1rem;font-size:.78rem;font-weight:700;text-transform:uppercase;letter-spacing:.8px;display:flex;align-items:center;gap:.5rem;}
.dual-label.t1{color:#4f7cff;border-right:3px solid #333;}
.dual-label.t2{color:#00d4aa;}
.dual-indicator{display:inline-block;width:8px;height:8px;border-radius:50%;}
.dual-indicator.t1{background:#4f7cff;}
.dual-indicator.t2{background:#00d4aa;}
table.ss-dual{border-collapse:collapse;font-family:'Segoe UI',system-ui,sans-serif;font-size:.82rem;white-space:nowrap;width:100%;}
table.ss-dual thead.col-hdr tr th{background:#f2f2f2;color:#444;font-weight:700;font-size:.72rem;padding:4px 10px;border:1px solid #c8c8c8;text-align:center;position:sticky;top:0;z-index:4;user-select:none;}
table.ss-dual thead.col-hdr tr th.corner{position:sticky;left:0;z-index:5;width:36px;min-width:36px;}
table.ss-dual tbody tr td{padding:4px 8px;border:1px solid #d0d0d0;color:#1a1a1a;background:#fff;min-width:64px;max-width:160px;overflow:hidden;text-overflow:ellipsis;vertical-align:middle;font-size:.8rem;}
table.ss-dual tbody tr:nth-child(even) td{background:#fafafa;}
table.ss-dual tbody tr td.rn{background:#f2f2f2 !important;color:#888;font-size:.7rem;font-weight:700;text-align:center;border-right:2px solid #bbb;position:sticky;left:0;z-index:2;width:36px;min-width:36px;user-select:none;}
table.ss-dual tbody tr td.cm{background:#e6f4ea !important;color:#1a6e3d;}
table.ss-dual tbody tr td.cd{background:#fce8e8 !important;color:#b91c1c;font-weight:700;outline:2px solid #f08080;outline-offset:-1px;}
table.ss-dual tbody tr td.ck{background:#fff8e1 !important;color:#92670a;font-style:italic;outline:1px solid #ffd54f;}
table.ss-dual tbody tr td.empty-fill{background:#f8f8f8 !important;color:#ccc;}
table.ss-dual tbody tr td.cd.t2val{background:#e8f8f5 !important;color:#006d5b;font-weight:700;outline:2px solid #00d4aa;outline-offset:-1px;}
table.ss-dual tbody tr:hover td:not(.rn){filter:brightness(.95);}
.sync-scroll-note{font-size:.72rem;color:var(--muted);text-align:center;margin-top:.4rem;}
.legend{display:flex;gap:1.4rem;flex-wrap:wrap;margin-bottom:.85rem;font-size:.82rem;align-items:center;}
.legend-item{display:flex;align-items:center;gap:.4rem;}
.ld{width:14px;height:14px;border-radius:3px;border:1px solid rgba(0,0,0,.1);}
.l-m{background:#e6f4ea;}
.l-d1{background:#fce8e8;}
.l-d2{background:#e8f8f5;}
.l-k{background:#fff8e1;}
.match-banner{background:rgba(0,212,170,.12);border:1px solid var(--accent2);color:var(--accent2);border-radius:8px;padding:.7rem 1.2rem;font-size:.9rem;font-weight:600;margin-bottom:.9rem;display:flex;align-items:center;gap:.5rem;}
.all-good{text-align:center;padding:2.5rem;color:var(--accent2);font-size:1.15rem;}
.all-good span{display:block;font-size:3rem;margin-bottom:.5rem;}
.diff-wrap{overflow-x:auto;border-radius:8px;border:1px solid var(--border);}
table.diff-list{width:100%;border-collapse:collapse;font-size:.84rem;}
table.diff-list th{background:var(--surface2);padding:.6rem 1rem;text-align:left;color:var(--muted);font-size:.73rem;text-transform:uppercase;letter-spacing:.5px;border-bottom:1px solid var(--border);}
table.diff-list td{padding:.52rem 1rem;border-bottom:1px solid var(--border);}
table.diff-list tr:last-child td{border-bottom:none;}
table.diff-list tr:hover td{background:var(--surface2);}
.badge{display:inline-block;padding:.14rem .5rem;border-radius:4px;font-size:.7rem;font-weight:700;text-transform:uppercase;}
.badge.bd{background:#3d1a1a;color:var(--danger);border:1px solid #ff4d6d;}
.badge.bm{background:#2d2510;color:var(--warn);border:1px solid var(--warn);}
.val-old{color:var(--danger);font-family:var(--font);}
.val-new{color:var(--accent2);font-family:var(--font);}
.export-btn{background:var(--surface2);border:1px solid var(--border);color:var(--text);border-radius:6px;padding:.4rem 1rem;font-size:.8rem;cursor:pointer;font-family:var(--ui);transition:border-color .2s;}
.export-btn:hover{border-color:var(--accent);color:var(--accent);}
.raw-toggle{font-size:.76rem;color:var(--accent);cursor:pointer;text-decoration:underline;display:inline-block;margin-top:.5rem;}
.raw-box{display:none;background:var(--bg);border:1px solid var(--border);border-radius:8px;padding:.75rem;font-family:var(--font);font-size:.72rem;line-height:1.5;max-height:200px;overflow-y:auto;margin-top:.4rem;white-space:pre-wrap;}
.raw-box.open{display:block;}
.tip{background:#151c35;border:1px solid #2a3560;border-radius:8px;padding:.75rem 1rem;font-size:.8rem;color:var(--muted);margin-top:.8rem;line-height:1.6;}
.tip strong{color:var(--accent2);}
</style>
</head>
<body>

<?php $activePage = 'data'; require 'nav.php'; ?>

<div class="page">

<div class="header">
  <h1>&#9889; Data Comparator <span style="font-size:1rem;opacity:.5">v7</span></h1>
  <p>Screenshot upload &middot; Paste text &middot; <strong style="color:var(--csv)">Drag CSV files</strong> &mdash; finds every mismatch, highlights every match. Side-by-Side View included.</p>
</div>

<?php if ($error): ?>
<div class="error-box">&#9888;&#65039; <?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<div class="card">
  <div class="card-title">&#128229; Input Mode</div>
  <form method="POST" enctype="multipart/form-data" id="main-form">
    <input type="hidden" name="mode" id="mode-input" value="<?= htmlspecialchars($_POST['mode'] ?? 'csv') ?>">

    <div class="mode-tabs">
      <button type="button" class="mode-tab csv-tab <?= ($_POST['mode']??'csv')==='csv'?'active':'' ?>" id="tab-csv" onclick="setMode('csv')">&#128194; Drag CSV File</button>
      <button type="button" class="mode-tab <?= ($_POST['mode']??'csv')==='text'?'active':'' ?>" id="tab-txt" onclick="setMode('text')">&#128221; Paste Text / CSV</button>
      <button type="button" class="mode-tab <?= ($_POST['mode']??'csv')==='image'?'active':'' ?>" id="tab-img" onclick="setMode('image')">&#128247; Screenshot Upload</button>
    </div>

    <div id="panel-csv" style="display:<?= ($_POST['mode']??'csv')==='csv'?'block':'none' ?>">
      <div class="grid2">
        <div style="min-width:0;">
          <label>&#128194; CSV File 1 &mdash; Source / Original</label>
          <div class="csv-dz" id="csv-dz1" ondragover="csvOver(event,'csv-dz1')" ondragleave="csvLeave('csv-dz1')" ondrop="csvDrop(event,'csv-dz1','table1','csv-info1','csv-prev1')">
            <input type="file" accept=".csv,.tsv,.txt" id="csv-file1" onchange="csvPicked(this,'csv-dz1','table1','csv-info1','csv-prev1')">
            <div id="csv-empty1">
              <div class="dz-icon">&#128196;</div>
              <div class="csv-dz-title">Drop CSV here</div>
              <div class="csv-dz-sub">or click to browse</div>
              <div class="csv-badge">CSV &middot; TSV &middot; TXT</div>
            </div>
            <div class="csv-info" id="csv-info1">
              <div style="font-size:2rem">&#9989;</div>
              <div class="csv-fname" id="csv-fname1"></div>
              <div class="csv-fmeta" id="csv-fmeta1"></div>
              <button type="button" class="csv-clear" onclick="csvClear('csv-dz1','table1','csv-info1','csv-empty1','csv-prev1',event)">&#10005; Remove</button>
            </div>
          </div>
          <div id="csv-prev1" class="csv-prev-wrap" style="display:none"></div>
        </div>
        <div style="min-width:0;">
          <label>&#128194; CSV File 2 &mdash; Target / To Compare</label>
          <div class="csv-dz" id="csv-dz2" ondragover="csvOver(event,'csv-dz2')" ondragleave="csvLeave('csv-dz2')" ondrop="csvDrop(event,'csv-dz2','table2','csv-info2','csv-prev2')">
            <input type="file" accept=".csv,.tsv,.txt" id="csv-file2" onchange="csvPicked(this,'csv-dz2','table2','csv-info2','csv-prev2')">
            <div id="csv-empty2">
              <div class="dz-icon">&#128196;</div>
              <div class="csv-dz-title">Drop CSV here</div>
              <div class="csv-dz-sub">or click to browse</div>
              <div class="csv-badge">CSV &middot; TSV &middot; TXT</div>
            </div>
            <div class="csv-info" id="csv-info2">
              <div style="font-size:2rem">&#9989;</div>
              <div class="csv-fname" id="csv-fname2"></div>
              <div class="csv-fmeta" id="csv-fmeta2"></div>
              <button type="button" class="csv-clear" onclick="csvClear('csv-dz2','table2','csv-info2','csv-empty2','csv-prev2',event)">&#10005; Remove</button>
            </div>
          </div>
          <div id="csv-prev2" class="csv-prev-wrap" style="display:none"></div>
        </div>
      </div>
      <textarea name="table1" id="table1" style="display:none"><?= htmlspecialchars($_POST['table1'] ?? '') ?></textarea>
      <textarea name="table2" id="table2" style="display:none"><?= htmlspecialchars($_POST['table2'] ?? '') ?></textarea>
    </div>

    <div id="panel-image" style="display:<?= ($_POST['mode']??'csv')==='image'?'block':'none' ?>">
      <div class="grid2">
        <div style="min-width:0;">
          <label>&#128247; Screenshot 1</label>
          <div class="drop-zone" id="dz1" ondragover="dzDrag(event,this)" ondragleave="dzLeave(this)" ondrop="dzDrop(event,'img1','prev1','fn1',this)">
            <span class="dz-icon">&#128444;&#65039;</span>
            <span class="dz-lbl">Click or drag &amp; drop<br><small>PNG &middot; JPG &middot; WEBP</small></span>
            <input type="file" name="img1" id="img1" accept="image/*" onchange="prevFile(this,'prev1','fn1','dz1')">
            <img id="prev1" class="dz-preview"><span id="fn1" class="dz-fname"></span>
          </div>
        </div>
        <div style="min-width:0;">
          <label>&#128247; Screenshot 2</label>
          <div class="drop-zone" id="dz2" ondragover="dzDrag(event,this)" ondragleave="dzLeave(this)" ondrop="dzDrop(event,'img2','prev2','fn2',this)">
            <span class="dz-icon">&#128444;&#65039;</span>
            <span class="dz-lbl">Click or drag &amp; drop<br><small>PNG &middot; JPG &middot; WEBP</small></span>
            <input type="file" name="img2" id="img2" accept="image/*" onchange="prevFile(this,'prev2','fn2','dz2')">
            <img id="prev2" class="dz-preview"><span id="fn2" class="dz-fname"></span>
          </div>
        </div>
      </div>
      <div class="tip">&#128161; <strong>Best results:</strong> Full-resolution screenshots with clear readable text.</div>
    </div>

    <div id="panel-text" style="display:<?= ($_POST['mode']??'csv')==='text'?'block':'none' ?>">
      <div class="grid2">
        <div style="min-width:0;">
          <label>Table 1 &mdash; Source</label>
          <textarea name="table1_txt" id="table1_txt" placeholder="Paste tab-separated or CSV data..."><?= htmlspecialchars($_POST['table1_txt'] ?? '') ?></textarea>
        </div>
        <div style="min-width:0;">
          <label>Table 2 &mdash; Target</label>
          <textarea name="table2_txt" id="table2_txt" placeholder="Paste the second table here..."><?= htmlspecialchars($_POST['table2_txt'] ?? '') ?></textarea>
        </div>
      </div>
    </div>

    <button type="submit" class="btn" onclick="prepareSubmit()">&#128269; Compare Tables</button>
  </form>
</div>

<?php if ($result): ?>
<?php
$total      = $result['total_cells'];
$matched    = $result['matched'];
$mismatched = $result['mismatched'];
$missing    = $result['missing_t1'] + $result['missing_t2'];
$pct        = $total > 0 ? round($matched / $total * 100, 1) : 0;
$diffs      = count($result['differences']);
?>

<?php if ($result['mode'] === 'image'): ?>
<div class="card">
  <div class="card-title">&#128302; OCR Extracted Text</div>
  <div class="grid2">
    <div>
      <span class="raw-toggle" onclick="toggleRaw('raw1')">&#9654; Show extracted text 1</span>
      <div id="raw1" class="raw-box"><?= htmlspecialchars($result['ocr1']) ?></div>
    </div>
    <div>
      <span class="raw-toggle" onclick="toggleRaw('raw2')">&#9654; Show extracted text 2</span>
      <div id="raw2" class="raw-box"><?= htmlspecialchars($result['ocr2']) ?></div>
    </div>
  </div>
</div>
<?php endif; ?>

<div class="card">
  <div class="card-title">&#128202; Summary</div>
  <div class="stats">
    <div class="stat"><div class="num"><?= number_format($total) ?></div><div class="lbl">Total Cells</div></div>
    <div class="stat s-match">
      <div class="num"><?= number_format($matched) ?></div><div class="lbl">Matched</div>
      <div class="pct-bar"><div class="pct-fill" style="width:<?= $pct ?>%"></div></div>
    </div>
    <div class="stat s-diff"><div class="num"><?= number_format($mismatched) ?></div><div class="lbl">Mismatched</div></div>
    <div class="stat s-miss"><div class="num"><?= number_format($missing) ?></div><div class="lbl">Missing</div></div>
    <div class="stat"><div class="num"><?= $pct ?>%</div><div class="lbl">Match Rate</div></div>
  </div>
</div>

<div class="card">
  <div class="tabs">
    <button class="tab-btn active" onclick="switchTab('dual',this)">&#9707; Side-by-Side View</button>
    <button class="tab-btn" onclick="switchTab('cmp',this)">&#128202; Merged View</button>
    <button class="tab-btn" onclick="switchTab('diffs',this)">&#128308; Differences (<?= $diffs ?>)</button>
  </div>

  <!-- TAB 1: SIDE-BY-SIDE -->
  <div id="tab-dual" class="tab-panel active">
    <?php if ($diffs === 0): ?>
    <div class="match-banner">&#9989; All <?= number_format($total) ?> cells match perfectly!</div>
    <?php endif; ?>
    <div class="legend">
      <div class="legend-item"><div class="ld l-m"></div> Match</div>
      <div class="legend-item"><div class="ld l-d1"></div> Table 1 value (mismatch)</div>
      <div class="legend-item"><div class="ld l-d2"></div> Table 2 value (mismatch)</div>
      <div class="legend-item"><div class="ld l-k"></div> Missing cell</div>
    </div>
    <?php
    $grid    = $result['grid'];
    $numCols = $result['max_cols'];
    $maxRows = $result['max_rows'];
    ?>
    <div class="dual-header">
      <div class="dual-label t1"><span class="dual-indicator t1"></span> Table 1 &mdash; Source / Original</div>
      <div class="dual-label t2"><span class="dual-indicator t2"></span> Table 2 &mdash; Target / To Compare</div>
    </div>
    <div class="dual-wrap" id="dual-wrap">
      <div class="dual-pane" id="pane-left">
        <table class="ss-dual">
          <thead class="col-hdr"><tr><th class="corner">#</th><?php for ($c = 0; $c < $numCols; $c++): ?><th><?= colLabel($c) ?></th><?php endfor; ?></tr></thead>
          <tbody>
            <?php foreach ($grid as $ri => $row): ?>
            <tr><td class="rn"><?= $ri + 1 ?></td>
            <?php foreach ($row as $ci => $cell):
              $cls = match($cell['status']) { 'match'=>'cm','diff'=>'cd','missing1'=>'ck','missing2'=>'ck',default=>'' };
              $tip = match($cell['status']) { 'diff'=>'T1: '.$cell['v1'].'  ≠  T2: '.$cell['v2'],'missing1'=>'Missing in T1','missing2'=>'Only in T1: '.$cell['v1'],default=>$cell['v1'] };
            ?><td class="<?= $cls ?>" title="<?= htmlspecialchars($tip) ?>"><?= $cell['status']==='missing1' ? '<em style="color:#bbb">—</em>' : htmlspecialchars($cell['v1']) ?></td><?php endforeach; ?>
            <?php for ($pad = count($row); $pad < $numCols; $pad++): ?><td class="empty-fill"></td><?php endfor; ?>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="dual-pane" id="pane-right">
        <table class="ss-dual">
          <thead class="col-hdr"><tr><th class="corner">#</th><?php for ($c = 0; $c < $numCols; $c++): ?><th><?= colLabel($c) ?></th><?php endfor; ?></tr></thead>
          <tbody>
            <?php foreach ($grid as $ri => $row): ?>
            <tr><td class="rn"><?= $ri + 1 ?></td>
            <?php foreach ($row as $ci => $cell):
              $cls = match($cell['status']) { 'match'=>'cm','diff'=>'cd t2val','missing1'=>'ck','missing2'=>'ck',default=>'' };
              $tip = match($cell['status']) { 'diff'=>'T2: '.$cell['v2'].'  ≠  T1: '.$cell['v1'],'missing2'=>'Missing in T2','missing1'=>'Only in T2: '.$cell['v2'],default=>$cell['v2'] };
            ?><td class="<?= $cls ?>" title="<?= htmlspecialchars($tip) ?>"><?= $cell['status']==='missing2' ? '<em style="color:#bbb">—</em>' : htmlspecialchars($cell['v2']) ?></td><?php endforeach; ?>
            <?php for ($pad = count($row); $pad < $numCols; $pad++): ?><td class="empty-fill"></td><?php endfor; ?>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <p class="sync-scroll-note">&#8597; Both panes scroll vertically in sync</p>
  </div>

  <!-- TAB 2: MERGED VIEW -->
  <div id="tab-cmp" class="tab-panel">
    <?php if ($diffs === 0): ?>
    <div class="match-banner">&#9989; All <?= number_format($total) ?> cells match perfectly!</div>
    <?php endif; ?>
    <div class="legend">
      <div class="legend-item"><div class="ld l-m"></div> Match</div>
      <div class="legend-item"><div class="ld l-d1"></div> Mismatch</div>
      <div class="legend-item"><div class="ld l-k"></div> Missing cell</div>
      <span style="margin-left:auto;font-size:.74rem;color:var(--muted);">Hover any cell for tooltip</span>
    </div>
    <?php
    $headers = $result['t1_raw'][0] ?? [];
    $dataRows = $result['grid'];
    $hasLabel = !empty($headers) && !is_numeric(trim($headers[0]));
    ?>
    <div class="ss-wrap">
      <table class="ss">
        <thead class="col-hdr"><tr><th class="corner"></th><?php for ($c = 0; $c < $numCols; $c++): ?><th><?= colLabel($c) ?></th><?php endfor; ?></tr></thead>
        <tbody>
          <?php foreach ($dataRows as $ri => $row): ?>
          <tr><td class="rn"><?= $ri + 1 ?></td>
          <?php foreach ($row as $ci => $cell):
            $isLabel = ($ci === 0 && $hasLabel);
            $base = match($cell['status']) { 'match'=>'cm','diff'=>'cd','missing1','missing2'=>'ck',default=>'' };
            $cls = $isLabel ? trim('rl '.$base) : $base;
            if ($cell['status'] === 'diff') {
              $tip = 'T1: '.$cell['v1'].'  →  T2: '.$cell['v2'];
              $d1 = htmlspecialchars($cell['v1']); $d2 = htmlspecialchars($cell['v2']);
            } elseif ($cell['status'] === 'missing1') {
              $tip = 'Only in T2: '.$cell['v2']; $d1 = '&#8212;'; $d2 = '';
            } elseif ($cell['status'] === 'missing2') {
              $tip = 'Only in T1: '.$cell['v1']; $d1 = htmlspecialchars($cell['v1']); $d2 = '';
            } else {
              $tip = $cell['v1']; $d1 = htmlspecialchars($cell['v1']); $d2 = '';
            }
          ?><td class="<?= $cls ?>" title="<?= htmlspecialchars($tip) ?>"><?php if ($cell['status']==='diff'): ?><div class="ci"><span class="cv1"><?= $d1 ?></span><span class="cv2"><?= $d2 ?></span></div><?php else: ?><?= $d1 ?><?php endif; ?></td><?php endforeach; ?>
          <?php for ($pad = count($row); $pad < $numCols; $pad++): ?><td></td><?php endfor; ?>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <!-- TAB 3: DIFFERENCES -->
  <div id="tab-diffs" class="tab-panel">
    <?php if (empty($result['differences'])): ?>
      <div class="all-good"><span>&#9989;</span>No differences found!</div>
    <?php else: ?>
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.75rem;">
        <span style="color:var(--muted);font-size:.85rem;"><?= $diffs ?> difference(s) found</span>
        <button class="export-btn" onclick="exportDiff()">&#8595; Export CSV</button>
      </div>
      <div class="diff-wrap">
        <table class="diff-list" id="diff-table">
          <thead><tr><th>#</th><th>Row</th><th>Col</th><th>Type</th><th>Table 1 (Source)</th><th>Table 2 (Target)</th></tr></thead>
          <tbody>
            <?php foreach ($result['differences'] as $i => $d): ?>
            <?php $isM = ($d['table1']==='(missing)' || $d['table2']==='(missing)'); ?>
            <tr>
              <td style="color:var(--muted)"><?= $i+1 ?></td>
              <td><?= $d['row'] ?></td><td><?= $d['col'] ?></td>
              <td><span class="badge <?= $isM?'bm':'bd' ?>"><?= $isM?'Missing':'Mismatch' ?></span></td>
              <td><span class="val-old"><?= htmlspecialchars($d['table1']) ?></span></td>
              <td><span class="val-new"><?= htmlspecialchars($d['table2']) ?></span></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

</div><!-- /.page -->

<script>
function setMode(m){
  document.getElementById('mode-input').value=m;
  ['csv','text','image'].forEach(k=>{
    document.getElementById('panel-'+k).style.display=m===k?'block':'none';
    document.getElementById('tab-'+(k==='text'?'txt':k==='image'?'img':k)).classList.toggle('active',m===k);
  });
}
function csvOver(e,id){e.preventDefault();e.dataTransfer.dropEffect='copy';document.getElementById(id).classList.add('drag-over');}
function csvLeave(id){document.getElementById(id).classList.remove('drag-over');}
function csvDrop(e,dzId,taId,infoId,prevId){
  e.preventDefault();document.getElementById(dzId).classList.remove('drag-over');
  const file=e.dataTransfer.files[0];if(!file)return;
  const ext=file.name.split('.').pop().toLowerCase();
  if(!['csv','tsv','txt'].includes(ext)){alert('Please drop a .csv, .tsv, or .txt file.');return;}
  loadCsv(file,dzId,taId,infoId,prevId);
}
function csvPicked(input,dzId,taId,infoId,prevId){const file=input.files[0];if(!file)return;loadCsv(file,dzId,taId,infoId,prevId);}
function loadCsv(file,dzId,taId,infoId,prevId){
  const reader=new FileReader();
  reader.onload=ev=>{
    const content=ev.target.result;
    document.getElementById(taId).value=content;
    const lines=content.split(/\r\n|\r|\n/).filter(l=>l.trim());
    const num=dzId.slice(-1);
    document.getElementById('csv-fname'+num).textContent=file.name;
    document.getElementById('csv-fmeta'+num).textContent=lines.length+' rows \u00b7 '+(file.size/1024).toFixed(1)+' KB';
    document.getElementById(dzId).classList.add('has-file');
    document.getElementById('csv-empty'+num).style.display='none';
    document.getElementById(infoId).classList.add('show');
    renderPreview(lines,prevId);
  };
  reader.readAsText(file);
}
function renderPreview(lines,prevId){
  const wrap=document.getElementById(prevId);
  const preview=lines.slice(0,6);
  const delim=preview[0]?.includes('\t')?'\t':',';
  const rows=preview.map(l=>l.split(delim));
  const maxCols=Math.max(...rows.map(r=>r.length));
  const cap=Math.min(maxCols,8);
  let h='<table><thead><tr>';
  rows[0].slice(0,cap).forEach(c=>h+='<th>'+esc(c)+'</th>');
  if(maxCols>cap)h+='<th>\u2026</th>';
  h+='</tr></thead><tbody>';
  rows.slice(1).forEach(row=>{h+='<tr>';row.slice(0,cap).forEach(c=>h+='<td>'+esc(c)+'</td>');if(maxCols>cap)h+='<td>\u2026</td>';h+='</tr>';});
  h+='</tbody></table>';
  wrap.innerHTML=h;wrap.style.display='block';
}
function csvClear(dzId,taId,infoId,emptyId,prevId,e){
  e.stopPropagation();const num=dzId.slice(-1);
  document.getElementById(taId).value='';
  document.getElementById(infoId).classList.remove('show');
  document.getElementById(emptyId).style.display='';
  document.getElementById(dzId).classList.remove('has-file');
  document.getElementById(prevId).style.display='none';
  document.getElementById(prevId).innerHTML='';
  const inp=document.getElementById('csv-file'+num);if(inp)inp.value='';
}
function prepareSubmit(){
  const mode=document.getElementById('mode-input').value;
  if(mode==='text'){
    const v1=document.getElementById('table1_txt')?.value||'';
    const v2=document.getElementById('table2_txt')?.value||'';
    let h1=document.getElementById('table1');
    let h2=document.getElementById('table2');
    if(!h1){h1=document.createElement('textarea');h1.name='table1';h1.id='table1';h1.style.display='none';document.getElementById('main-form').appendChild(h1);}
    if(!h2){h2=document.createElement('textarea');h2.name='table2';h2.id='table2';h2.style.display='none';document.getElementById('main-form').appendChild(h2);}
    h1.value=v1;h2.value=v2;
  }
}
function prevFile(input,prevId,fnId,dzId){
  const file=input.files[0];if(!file)return;
  const dz=document.getElementById(dzId);
  const prev=document.getElementById(prevId);
  prev.src=URL.createObjectURL(file);prev.style.display='block';
  dz.querySelector('.dz-icon').style.display='none';
  dz.querySelector('.dz-lbl').style.display='none';
  document.getElementById(fnId).textContent=file.name;
}
function dzDrag(e,el){e.preventDefault();el.classList.add('drag');}
function dzLeave(el){el.classList.remove('drag');}
function dzDrop(e,inputId,prevId,fnId,el){
  e.preventDefault();el.classList.remove('drag');
  const file=e.dataTransfer.files[0];if(!file)return;
  const dt=new DataTransfer();dt.items.add(file);
  const input=document.getElementById(inputId);input.files=dt.files;
  prevFile(input,prevId,fnId,el.id);
}
function switchTab(name,btn){
  document.querySelectorAll('.tab-panel').forEach(p=>p.classList.remove('active'));
  document.querySelectorAll('.tab-btn').forEach(b=>b.classList.remove('active'));
  document.getElementById('tab-'+name).classList.add('active');
  btn.classList.add('active');
}
function toggleRaw(id){
  const el=document.getElementById(id);el.classList.toggle('open');
  el.previousElementSibling.textContent=el.previousElementSibling.textContent.replace(/[\u25ba\u25bc]/,el.classList.contains('open')?'\u25bc':'\u25ba');
}
function exportDiff(){
  const t=document.getElementById('diff-table');if(!t)return;
  const rows=[...t.rows].map(r=>[...r.cells].map(c=>'"'+c.innerText.replace(/"/g,'""')+'"').join(','));
  const a=document.createElement('a');
  a.href=URL.createObjectURL(new Blob([rows.join('\n')],{type:'text/csv'}));
  a.download='differences.csv';a.click();
}
(function(){
  let syncing=false;
  function syncScroll(src,dest){if(syncing)return;syncing=true;dest.scrollTop=src.scrollTop;requestAnimationFrame(()=>syncing=false);}
  window.addEventListener('DOMContentLoaded',()=>{
    const L=document.getElementById('pane-left');
    const R=document.getElementById('pane-right');
    if(L&&R){L.addEventListener('scroll',()=>syncScroll(L,R));R.addEventListener('scroll',()=>syncScroll(R,L));}
  });
})();
function esc(s){return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');}
</script>
</body>
</html>