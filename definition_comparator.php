<?php
/**
 * Definition Text Comparator
 * Full raw text displayed in two boxes + match analysis below
 */

ini_set('display_errors', 1);
error_reporting(E_ALL);

$result  = null;
$error   = null;
$ocr1    = '';
$ocr2    = '';

// ─── helpers ──────────────────────────────────────────────────────────────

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
    $tmp = sys_get_temp_dir() . '/upload_' . uniqid() . '.' . $ext;
    return move_uploaded_file($file['tmp_name'], $tmp) ? $tmp : null;
}

function parseDefinitions(string $raw): array {
    $lines   = preg_split('/\r\n|\r|\n/', $raw);
    $entries = [];
    $current = null;
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') continue;
        if (preg_match('/^(show table|metadata|footnotes|definition|source of definitions?)/i', $line)) continue;
        if (preg_match('/^([A-Z][A-Za-z\/,\s\'\.\(\)]{2,60}?)\s*[-–—:]\s*(.+)$/u', $line, $m)) {
            if ($current) $entries[] = $current;
            $current = ['term' => trim($m[1]), 'text' => trim($m[2])];
        } elseif ($current) {
            $current['text'] .= ' ' . $line;
        } else {
            $entries[] = ['term' => substr($line, 0, 60), 'text' => $line];
        }
    }
    if ($current) $entries[] = $current;
    return $entries;
}

function normText(string $s): string {
    return trim(preg_replace(['/\s+/','/[^\w\s]/'], [' ',''], mb_strtolower($s)));
}

function similarity(string $a, string $b): float {
    $a = normText($a); $b = normText($b);
    if ($a === '' && $b === '') return 1.0;
    if ($a === '' || $b === '') return 0.0;
    similar_text($a, $b, $pct);
    return $pct / 100;
}

function compareDefinitions(array $defs1, array $defs2): array {
    $map2 = [];
    foreach ($defs2 as $d) $map2[normText($d['term'])] = $d;

    $results     = [];
    $matched2    = [];

    foreach ($defs1 as $d1) {
        $bestKey = null; $bestSim = 0.0;
        foreach ($map2 as $k2 => $d2) {
            $s = similarity($d1['term'], $d2['term']);
            if ($s > $bestSim) { $bestSim = $s; $bestKey = $k2; }
        }
        if ($bestKey !== null && $bestSim >= 0.6) {
            $d2      = $map2[$bestKey];
            $matched2[] = $bestKey;
            $textSim = similarity($d1['text'], $d2['text']);
            $status  = $textSim >= 0.90 ? 'match' : ($textSim >= 0.70 ? 'partial' : 'diff');
            $results[] = compact('status','textSim','bestSim') + [
                'term1'=>$d1['term'],'text1'=>$d1['text'],
                'term2'=>$d2['term'],'text2'=>$d2['text'],
            ];
        } else {
            $results[] = ['status'=>'only1','textSim'=>0,'bestSim'=>0,
                'term1'=>$d1['term'],'text1'=>$d1['text'],'term2'=>'','text2'=>''];
        }
    }
    foreach ($map2 as $k2 => $d2) {
        if (!in_array($k2, $matched2, true))
            $results[] = ['status'=>'only2','textSim'=>0,'bestSim'=>0,
                'term1'=>'','text1'=>'','term2'=>$d2['term'],'text2'=>$d2['text']];
    }
    return $results;
}

// ─── request ──────────────────────────────────────────────────────────────

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $mode = $_POST['mode'] ?? 'text';
    if ($mode === 'image') {
        $p1 = isset($_FILES['img1']) ? saveUpload($_FILES['img1']) : null;
        $p2 = isset($_FILES['img2']) ? saveUpload($_FILES['img2']) : null;
        if (!$p1 || !$p2) { $error = 'Please upload valid image files for both slots.'; }
        else {
            $ocr1 = runOcr($p1); $ocr2 = runOcr($p2);
            @unlink($p1); @unlink($p2);
            if (trim($ocr1)===''||trim($ocr2)==='') $error = 'OCR could not extract text. Try higher-resolution screenshots.';
        }
    } else {
        $ocr1 = $_POST['text1'] ?? ''; $ocr2 = $_POST['text2'] ?? '';
        if (trim($ocr1)===''||trim($ocr2)==='') $error = 'Please fill in both text fields.';
    }

    if (!$error && trim($ocr1)!=='' && trim($ocr2)!=='') {
        $defs1 = parseDefinitions($ocr1);
        $defs2 = parseDefinitions($ocr2);
        if (empty($defs1)||empty($defs2)) {
            $error = 'Could not parse definitions. Make sure text contains "Term - definition" lines.';
        } else {
            $comparisons = compareDefinitions($defs1, $defs2);
            $counts = ['match'=>0,'partial'=>0,'diff'=>0,'only1'=>0,'only2'=>0];
            foreach ($comparisons as $c) $counts[$c['status']]++;
            $result = compact('comparisons','counts','defs1','defs2','ocr1','ocr2') + ['total'=>count($comparisons)];
        }
    }
}

function pct(int $a, int $t): string { return $t > 0 ? round($a/$t*100,1).'%' : '0%'; }

// Build highlight map: for each term in each source, what status?
// Returns array of [start, end, status, sim] ranges in the raw text — too complex for server-side,
// so we'll do it client-side via JS token matching.
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Definition Comparator</title>
<style>
:root {
  --bg:#0f1117; --surface:#1a1d27; --surface2:#22263a; --border:#2e3352;
  --accent:#4f7cff; --teal:#00d4aa; --danger:#ff4d6d; --warn:#ffb347;
  --purple:#c47aff; --text:#e8eaf6; --muted:#8892b0;
  --font:'Segoe UI',system-ui,sans-serif; --mono:'Consolas','Courier New',monospace;
}
*{box-sizing:border-box;margin:0;padding:0}
body{background:var(--bg);color:var(--text);font-family:var(--font);min-height:100vh}
.page{padding:2rem 1rem 4rem}
.hdr{text-align:center;margin-bottom:2.5rem}
.hdr h1{font-size:2rem;font-weight:800;letter-spacing:-1px;
  background:linear-gradient(130deg,var(--accent),var(--teal));
  -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text}
.hdr p{color:var(--muted);margin-top:.5rem;font-size:.92rem}

.card{background:var(--surface);border:1px solid var(--border);border-radius:14px;
  padding:1.5rem;margin:0 auto 1.5rem;max-width:1400px}
.card-title{font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:1.2px;
  color:var(--accent);margin-bottom:1.2rem;display:flex;align-items:center;gap:.6rem}

.grid2{display:grid;grid-template-columns:1fr 1fr;gap:1.3rem}
@media(max-width:700px){.grid2{grid-template-columns:1fr}}

label{display:block;font-size:.82rem;color:var(--muted);margin-bottom:.35rem;font-weight:500}

.mode-tabs{display:flex;gap:.5rem;margin-bottom:1.4rem;flex-wrap:wrap}
.mode-tab{background:var(--surface2);border:1px solid var(--border);border-radius:8px;
  color:var(--muted);padding:.5rem 1.4rem;font-size:.9rem;cursor:pointer;
  transition:all .2s;font-family:var(--font)}
.mode-tab.active,.mode-tab:hover{background:var(--accent);color:#fff;border-color:var(--accent)}

.drop-zone{border:2px dashed var(--border);border-radius:10px;min-height:160px;
  display:flex;flex-direction:column;align-items:center;justify-content:center;
  gap:.5rem;cursor:pointer;transition:border-color .2s,background .2s;
  padding:1rem;text-align:center;position:relative;background:var(--bg)}
.drop-zone:hover,.drop-zone.drag{border-color:var(--accent);background:#191e35}
.drop-zone .dz-icon{font-size:2rem}
.drop-zone .dz-lbl{color:var(--muted);font-size:.82rem}
.drop-zone input[type=file]{position:absolute;inset:0;opacity:0;cursor:pointer;width:100%;height:100%}
.drop-zone .dz-preview{max-width:100%;max-height:120px;border-radius:6px;object-fit:cover;display:none}
.drop-zone .dz-fname{font-size:.74rem;color:var(--teal);margin-top:.2rem}

textarea{width:100%;height:210px;background:var(--bg);border:1px solid var(--border);
  border-radius:8px;color:var(--text);font-family:var(--mono);font-size:.78rem;
  padding:.75rem;resize:vertical;transition:border-color .2s;line-height:1.55}
textarea:focus{outline:none;border-color:var(--accent)}
.hint{font-size:.72rem;color:var(--muted);margin-top:.3rem;line-height:1.5}

.btn{display:inline-flex;align-items:center;gap:.5rem;
  background:linear-gradient(135deg,var(--accent),#6a4eff);
  color:#fff;border:none;border-radius:9px;padding:.75rem 2.2rem;
  font-size:1rem;font-weight:700;cursor:pointer;margin-top:1rem;
  transition:opacity .2s,transform .1s}
.btn:hover{opacity:.88;transform:translateY(-1px)}

.error-box{background:#3d1a1a;border:1px solid var(--danger);border-radius:9px;
  padding:.85rem 1.2rem;color:#ff8fa3;margin-bottom:1rem;max-width:1400px;
  margin-left:auto;margin-right:auto}

/* stats */
.stats{display:flex;flex-wrap:wrap;gap:1rem;margin-bottom:1rem}
.stat{flex:1;min-width:105px;background:var(--surface2);border:1px solid var(--border);
  border-radius:10px;padding:.85rem 1rem;text-align:center}
.stat .num{font-size:1.9rem;font-weight:800;line-height:1}
.stat .lbl{font-size:.7rem;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;margin-top:.2rem}
.s-match .num{color:var(--teal)} .s-partial .num{color:var(--warn)}
.s-diff .num{color:var(--danger)} .s-only .num{color:var(--purple)}
.pct-bar{height:4px;background:var(--border);border-radius:2px;margin-top:.4rem;overflow:hidden}
.pct-fill{height:100%;border-radius:2px}

/* legend */
.legend{display:flex;flex-wrap:wrap;gap:.55rem;align-items:center;margin-bottom:1.3rem;font-size:.77rem;color:var(--muted)}
.ld{display:inline-flex;align-items:center;gap:.3rem}
.ld-dot{width:11px;height:11px;border-radius:2px;flex-shrink:0}
.lm{background:rgba(0,212,170,.22);border:1px solid rgba(0,212,170,.6)}
.lp{background:rgba(255,179,71,.18);border:1px solid rgba(255,179,71,.6)}
.lf{background:rgba(255,77,109,.18);border:1px solid rgba(255,77,109,.6)}
.lo{background:rgba(196,122,255,.15);border:1px solid rgba(196,122,255,.5)}

/* ── the two big text panes ── */
.panes{display:grid;grid-template-columns:1fr 1fr;gap:1.2rem}
@media(max-width:760px){.panes{grid-template-columns:1fr}}

.text-pane{background:var(--bg);border:1px solid var(--border);border-radius:10px;overflow:hidden;display:flex;flex-direction:column}
.pane-hdr{padding:.6rem 1rem;background:var(--surface2);border-bottom:1px solid var(--border);
  font-size:.73rem;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:var(--muted);
  display:flex;align-items:center;gap:.45rem}
.ph-dot{width:8px;height:8px;border-radius:50%;flex-shrink:0}
.ph1{background:var(--accent)} .ph2{background:var(--teal)}

.pane-body{padding:1rem 1.1rem;font-family:var(--mono);font-size:.82rem;line-height:2;
  white-space:pre-wrap;word-break:break-word;flex:1;min-height:200px;overflow-y:auto}

/* highlight spans inside the pre */
.hl-match  {background:rgba(0,212,170,.18);border-bottom:2px solid rgba(0,212,170,.7);border-radius:2px;padding:0 1px}
.hl-partial{background:rgba(255,179,71,.16);border-bottom:2px solid rgba(255,179,71,.7);border-radius:2px;padding:0 1px}
.hl-diff   {background:rgba(255,77,109,.16);border-bottom:2px solid rgba(255,77,109,.7);border-radius:2px;padding:0 1px}
.hl-only   {background:rgba(196,122,255,.13);border-bottom:2px solid rgba(196,122,255,.55);border-radius:2px;padding:0 1px}

/* match detail table */
.match-table{width:100%;border-collapse:collapse;font-size:.82rem;margin-top:.5rem}
.match-table th{background:var(--surface2);color:var(--muted);font-size:.7rem;font-weight:700;
  text-transform:uppercase;letter-spacing:.6px;padding:.55rem .85rem;text-align:left;border-bottom:1px solid var(--border)}
.match-table td{padding:.6rem .85rem;border-bottom:1px solid rgba(46,51,82,.5);vertical-align:top;line-height:1.55}
.match-table tr:last-child td{border-bottom:none}
.match-table tr:hover td{background:rgba(255,255,255,.02)}

.badge{display:inline-block;padding:.12rem .5rem;border-radius:4px;font-size:.67rem;
  font-weight:700;text-transform:uppercase;letter-spacing:.4px;white-space:nowrap}
.b-match  {background:rgba(0,212,170,.15);color:var(--teal);  border:1px solid rgba(0,212,170,.4)}
.b-partial{background:rgba(255,179,71,.15);color:var(--warn);  border:1px solid rgba(255,179,71,.4)}
.b-diff   {background:rgba(255,77,109,.15);color:var(--danger);border:1px solid rgba(255,77,109,.4)}
.b-only   {background:rgba(196,122,255,.15);color:var(--purple);border:1px solid rgba(196,122,255,.4)}

.sim-pill{display:inline-block;font-size:.7rem;color:var(--muted);margin-left:.35rem}

.export-btn{background:var(--surface2);border:1px solid var(--border);color:var(--text);
  border-radius:6px;padding:.38rem .9rem;font-size:.78rem;cursor:pointer;
  font-family:var(--font);transition:border-color .2s;margin-left:auto}
.export-btn:hover{border-color:var(--accent);color:var(--accent)}

.tip{background:#151c35;border:1px solid #2a3560;border-radius:8px;
  padding:.7rem 1rem;font-size:.79rem;color:var(--muted);margin-top:.8rem;line-height:1.6}
.tip strong{color:var(--teal)}
</style>
</head>
<body>

<?php $activePage = 'definition'; require 'nav.php'; ?>

<div class="page">

<div class="hdr">
  <h1>&#128269; Definition Comparator</h1>
  <p>Paste or upload text — see both documents in full, with highlights showing what matches and what doesn't.</p>
</div>

<?php if ($error): ?>
<div class="error-box">&#9888;&#65039; <?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<!-- Input -->
<div class="card">
  <div class="card-title">&#128229; Input</div>
  <form method="POST" enctype="multipart/form-data" id="main-form">
    <input type="hidden" name="mode" id="mode-input" value="<?= htmlspecialchars($_POST['mode'] ?? 'image') ?>">

    <div class="mode-tabs">
      <button type="button" class="mode-tab <?= ($_POST['mode']??'image')==='image'?'active':'' ?>" id="tab-image" onclick="setMode('image')">&#128247; Screenshot Upload</button>
      <button type="button" class="mode-tab <?= ($_POST['mode']??'image')==='text' ?'active':'' ?>"  id="tab-text"  onclick="setMode('text')">&#128221; Paste Text</button>
    </div>

    <div id="panel-image" style="display:<?= ($_POST['mode']??'image')==='image'?'block':'none' ?>">
      <div class="grid2">
        <div>
          <label>&#128247; Screenshot 1 — Source</label>
          <div class="drop-zone" id="dz1" ondragover="dzDrag(event,this)" ondragleave="dzLeave(this)" ondrop="dzDrop(event,'img1','prev1','fname1',this)">
            <span class="dz-icon">&#128444;&#65039;</span>
            <span class="dz-lbl">Click or drag &amp; drop<br><small>PNG · JPG · WEBP</small></span>
            <input type="file" name="img1" id="img1" accept="image/*" onchange="prevFile(this,'prev1','fname1','dz1')">
            <img id="prev1" class="dz-preview"><span id="fname1" class="dz-fname"></span>
          </div>
        </div>
        <div>
          <label>&#128247; Screenshot 2 — Target</label>
          <div class="drop-zone" id="dz2" ondragover="dzDrag(event,this)" ondragleave="dzLeave(this)" ondrop="dzDrop(event,'img2','prev2','fname2',this)">
            <span class="dz-icon">&#128444;&#65039;</span>
            <span class="dz-lbl">Click or drag &amp; drop<br><small>PNG · JPG · WEBP</small></span>
            <input type="file" name="img2" id="img2" accept="image/*" onchange="prevFile(this,'prev2','fname2','dz2')">
            <img id="prev2" class="dz-preview"><span id="fname2" class="dz-fname"></span>
          </div>
        </div>
      </div>
      <div class="tip">&#128161; <strong>Tip:</strong> Full-resolution screenshots give the best OCR results.</div>
    </div>

    <div id="panel-text" style="display:<?= ($_POST['mode']??'image')==='text'?'block':'none' ?>">
      <div class="grid2">
        <div>
          <label>Definitions 1 — Source</label>
          <textarea name="text1" placeholder="Cash Costs - direct cash outlays...&#10;Non-Cash Costs - expenditures paid in kind..."><?= htmlspecialchars($_POST['text1'] ?? '') ?></textarea>
          <p class="hint">Format: Term - description (one per line)</p>
        </div>
        <div>
          <label>Definitions 2 — Target</label>
          <textarea name="text2" placeholder="Paste second set of definitions here..."><?= htmlspecialchars($_POST['text2'] ?? '') ?></textarea>
          <p class="hint">Terms are matched by name, then text content is compared</p>
        </div>
      </div>
    </div>

    <button type="submit" class="btn">&#9889; Compare</button>
  </form>
</div>

<?php if ($result): ?>
<?php
$c     = $result['counts'];
$total = $result['total'];
$comps = $result['comparisons'];
?>

<!-- Summary -->
<div class="card">
  <div class="card-title">&#128202; Summary</div>
  <div class="stats">
    <div class="stat"><div class="num" style="color:var(--text)"><?= $total ?></div><div class="lbl">Total</div></div>
    <div class="stat s-match">
      <div class="num"><?= $c['match'] ?></div><div class="lbl">&#9989; Exact Match</div>
      <div class="pct-bar"><div class="pct-fill" style="width:<?= pct($c['match'],$total) ?>;background:var(--teal)"></div></div>
    </div>
    <div class="stat s-partial">
      <div class="num"><?= $c['partial'] ?></div><div class="lbl">&#9888; Partial</div>
      <div class="pct-bar"><div class="pct-fill" style="width:<?= pct($c['partial'],$total) ?>;background:var(--warn)"></div></div>
    </div>
    <div class="stat s-diff">
      <div class="num"><?= $c['diff'] ?></div><div class="lbl">&#10060; Different</div>
      <div class="pct-bar"><div class="pct-fill" style="width:<?= pct($c['diff'],$total) ?>;background:var(--danger)"></div></div>
    </div>
    <div class="stat s-only">
      <div class="num"><?= $c['only1']+$c['only2'] ?></div><div class="lbl">&#128309; Unpaired</div>
    </div>
  </div>
</div>

<!-- Full text + highlights -->
<div class="card">
  <div class="card-title">&#128196; Full Text — Highlighted by Match Status</div>

  <div class="legend">
    <span style="margin-right:.2rem;font-weight:600">Key:</span>
    <span class="ld"><span class="ld-dot lm"></span>Exact match ≥90%</span>
    <span class="ld"><span class="ld-dot lp"></span>Partial 70–89%</span>
    <span class="ld"><span class="ld-dot lf"></span>Different &lt;70%</span>
    <span class="ld"><span class="ld-dot lo"></span>Only in one source</span>
  </div>

  <div class="panes">
    <!-- SOURCE -->
    <div class="text-pane">
      <div class="pane-hdr"><span class="ph-dot ph1"></span> Source — #1</div>
      <div class="pane-body" id="pane1-body"></div>
    </div>
    <!-- TARGET -->
    <div class="text-pane">
      <div class="pane-hdr"><span class="ph-dot ph2"></span> Target — #2</div>
      <div class="pane-body" id="pane2-body"></div>
    </div>
  </div>
</div>

<!-- Match detail table -->
<div class="card">
  <div class="card-title" style="justify-content:space-between">
    &#128203; Match Details
    <button class="export-btn" onclick="exportCSV()">&#8595; Export CSV</button>
  </div>
  <table class="match-table">
    <thead>
      <tr>
        <th style="width:120px">Status</th>
        <th>Term</th>
        <th>Source Text (#1)</th>
        <th>Target Text (#2)</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($comps as $comp):
      $term = $comp['term1'] ?: $comp['term2'];
      $sim  = round($comp['textSim']*100);
      [$badgeClass, $label] = match($comp['status']) {
        'match'   => ['b-match',   '&#9989; Match'],
        'partial' => ['b-partial', '&#9888; Partial'],
        'diff'    => ['b-diff',    '&#10060; Different'],
        'only1'   => ['b-only',    '&#128309; Only #1'],
        'only2'   => ['b-only',    '&#128309; Only #2'],
        default   => ['b-only',    $comp['status']],
      };
    ?>
    <tr>
      <td>
        <span class="badge <?= $badgeClass ?>"><?= $label ?></span>
        <?php if (!in_array($comp['status'],['only1','only2'])): ?>
        <span class="sim-pill"><?= $sim ?>%</span>
        <?php endif; ?>
      </td>
      <td><?= htmlspecialchars($term) ?></td>
      <td><?= $comp['text1'] ? htmlspecialchars($comp['text1']) : '<em style="color:var(--muted)">—</em>' ?></td>
      <td><?= $comp['text2'] ? htmlspecialchars($comp['text2']) : '<em style="color:var(--muted)">—</em>' ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<script>
// Data passed from PHP to JS
const defs1 = <?= json_encode(array_map(fn($d)=>['term'=>$d['term'],'text'=>$d['text']], $result['defs1']), JSON_UNESCAPED_UNICODE) ?>;
const defs2 = <?= json_encode(array_map(fn($d)=>['term'=>$d['term'],'text'=>$d['text']], $result['defs2']), JSON_UNESCAPED_UNICODE) ?>;
const comps = <?= json_encode($result['comparisons'], JSON_UNESCAPED_UNICODE) ?>;
const raw1  = <?= json_encode($result['ocr1'], JSON_UNESCAPED_UNICODE) ?>;
const raw2  = <?= json_encode($result['ocr2'], JSON_UNESCAPED_UNICODE) ?>;

// Build a lookup: normalised term → comparison record
function norm(s){ return s.toLowerCase().replace(/[^\w\s]/g,'').replace(/\s+/g,' ').trim(); }

const mapByTerm1 = {}, mapByTerm2 = {};
comps.forEach(c => {
  if(c.term1) mapByTerm1[norm(c.term1)] = c;
  if(c.term2) mapByTerm2[norm(c.term2)] = c;
});

function statusClass(s){
  return {match:'hl-match',partial:'hl-partial',diff:'hl-diff',only1:'hl-only',only2:'hl-only'}[s]||'hl-only';
}

function renderPane(defs, mapByTerm, containerId){
  const body = document.getElementById(containerId);
  body.innerHTML = '';

  defs.forEach(def => {
    const comp = mapByTerm[norm(def.term)];
    const sc   = comp ? statusClass(comp.status) : 'hl-only';
    const simPct = comp ? Math.round(comp.textSim * 100) : 0;

    const wrap = document.createElement('span');
    wrap.className = sc;
    wrap.style.display = 'block';
    wrap.style.marginBottom = '.15rem';
    wrap.style.borderRadius = '4px';
    wrap.style.padding = '.1rem .3rem';

    // term bold
    const termEl = document.createElement('strong');
    termEl.textContent = def.term;

    const sep = document.createTextNode(' — ');
    const txt = document.createTextNode(def.text);

    wrap.appendChild(termEl);
    wrap.appendChild(sep);
    wrap.appendChild(txt);

    // tiny sim label
    if(comp && !['only1','only2'].includes(comp.status)){
      const pill = document.createElement('span');
      pill.textContent = ' [' + simPct + '%]';
      pill.style.cssText = 'font-size:.68rem;opacity:.55;margin-left:.3rem';
      wrap.appendChild(pill);
    }

    body.appendChild(wrap);
    body.appendChild(document.createTextNode('\n'));
  });
}

renderPane(defs1, mapByTerm1, 'pane1-body');
renderPane(defs2, mapByTerm2, 'pane2-body');

// CSV export
const exportData = comps.map(c => ({
  'Term (Source)': c.term1, 'Term (Target)': c.term2,
  'Status': c.status, 'Text Similarity': Math.round(c.textSim*100)+'%',
  'Source Text': c.text1, 'Target Text': c.text2,
}));

function exportCSV(){
  const keys = Object.keys(exportData[0]);
  const rows = [keys, ...exportData.map(r => keys.map(k=>'"'+String(r[k]||'').replace(/"/g,'""')+'"'))];
  const csv  = rows.map(r=>r.join(',')).join('\n');
  const a    = document.createElement('a');
  a.href     = URL.createObjectURL(new Blob([csv],{type:'text/csv'}));
  a.download = 'definition_comparison.csv';
  a.click();
}
</script>

<?php endif; ?>
</div>

<script>
function setMode(m){
  document.getElementById('mode-input').value=m;
  document.getElementById('panel-image').style.display=m==='image'?'block':'none';
  document.getElementById('panel-text').style.display=m==='text'?'block':'none';
  document.getElementById('tab-image').classList.toggle('active',m==='image');
  document.getElementById('tab-text').classList.toggle('active',m==='text');
}
function prevFile(input,prevId,fnameId,dzId){
  const file=input.files[0]; if(!file) return;
  const prev=document.getElementById(prevId),fname=document.getElementById(fnameId),dz=document.getElementById(dzId);
  prev.src=URL.createObjectURL(file); prev.style.display='block';
  dz.querySelector('.dz-icon').style.display='none'; dz.querySelector('.dz-lbl').style.display='none';
  fname.textContent=file.name;
}
function dzDrag(e,el){e.preventDefault();el.classList.add('drag')}
function dzLeave(el){el.classList.remove('drag')}
function dzDrop(e,iId,pId,fId,el){
  e.preventDefault();el.classList.remove('drag');
  const file=e.dataTransfer.files[0]; if(!file) return;
  const dt=new DataTransfer(); dt.items.add(file);
  const inp=document.getElementById(iId); inp.files=dt.files;
  prevFile(inp,pId,fId,el.id);
}
</script>
</body>
</html>