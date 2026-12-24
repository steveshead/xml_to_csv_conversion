<?php
function iniBytes(string $v): int
{
    $n = (int)$v;
    $shifts = ['g' => 30, 'm' => 20, 'k' => 10];
    return $n << ($shifts[strtolower(substr(trim($v), -1))] ?? 0);
}
$maxBytes = min(iniBytes(ini_get('upload_max_filesize')), iniBytes(ini_get('post_max_size')));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>XML to CSV Converter</title>
<style>
  :root {
    --bg: #f6f7f9; --card: #fff; --text: #1b1f24; --muted: #616a76;
    --border: #dde1e6; --accent: #2563eb; --accent-soft: #eaf1ff;
    --ok: #15803d; --err: #b91c1c; --err-soft: #fdecec;
  }
  @media (prefers-color-scheme: dark) {
    :root {
      --bg: #111418; --card: #1a1e24; --text: #e8eaed; --muted: #9aa3ad;
      --border: #2e343c; --accent: #6b9bff; --accent-soft: #1c2740;
      --ok: #4ade80; --err: #f87171; --err-soft: #3a1d1d;
    }
  }
  * { box-sizing: border-box; }
  body {
    margin: 0; font: 15px/1.5 system-ui, -apple-system, "Segoe UI", sans-serif;
    background: var(--bg); color: var(--text);
  }
  main { max-width: 720px; margin: 0 auto; padding: 48px 20px 64px; }
  h1 { font-size: 26px; margin: 0 0 4px; letter-spacing: -0.01em; }
  .sub { color: var(--muted); margin: 0 0 28px; }

  #drop {
    display: flex; flex-direction: column; align-items: center; justify-content: center;
    gap: 10px; padding: 48px 24px; text-align: center; cursor: pointer;
    background: var(--card); border: 2px dashed var(--border); border-radius: 14px;
    transition: border-color .15s, background .15s;
  }
  #drop:hover, #drop:focus-visible { border-color: var(--accent); outline: none; }
  #drop.over { border-color: var(--accent); background: var(--accent-soft); }
  #drop svg { width: 44px; height: 44px; color: var(--accent); }
  #drop strong { font-size: 17px; }
  #drop .hint { color: var(--muted); font-size: 13px; }
  .btn {
    display: inline-block; padding: 8px 16px; border-radius: 8px; border: 0;
    background: var(--accent); color: #fff; font: inherit; font-weight: 600;
    text-decoration: none; cursor: pointer;
  }
  .btn.secondary { background: transparent; color: var(--accent); border: 1px solid var(--border); }
  .btn:hover { filter: brightness(1.08); }

  #jobs { list-style: none; padding: 0; margin: 24px 0 0; display: grid; gap: 12px; }
  .job { background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 16px 18px; }
  .job-head { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; }
  .job-name { font-weight: 600; overflow-wrap: anywhere; }
  .job-status { color: var(--muted); font-size: 13px; white-space: nowrap; }
  .job.done .job-status { color: var(--ok); }
  .job.error { border-color: var(--err); background: var(--err-soft); }
  .job.error .job-status { color: var(--err); }
  .err-msg { margin: 8px 0 0; color: var(--err); font-size: 14px; }

  .bar { height: 6px; background: var(--border); border-radius: 3px; overflow: hidden; margin-top: 12px; }
  .bar > div { height: 100%; width: 0; background: var(--accent); transition: width .2s; }
  .bar.busy > div {
    width: 35%; animation: slide 1.1s ease-in-out infinite;
  }
  @keyframes slide { from { transform: translateX(-100%); } to { transform: translateX(300%); } }

  table { width: 100%; border-collapse: collapse; margin-top: 12px; font-size: 14px; }
  td { padding: 8px 0; border-top: 1px solid var(--border); }
  td.num { text-align: right; color: var(--muted); font-variant-numeric: tabular-nums; padding-right: 16px; }
  td.act { text-align: right; width: 1%; white-space: nowrap; }
  td a { color: var(--accent); font-weight: 600; text-decoration: none; }
  td a:hover { text-decoration: underline; }
  .job-actions { display: flex; gap: 8px; margin-top: 14px; flex-wrap: wrap; }

  .note { margin-top: 32px; color: var(--muted); font-size: 13px; }
</style>
</head>
<body>
<main>
  <h1>XML to CSV Converter</h1>
  <p class="sub">Drop in XML files and download spreadsheet-ready CSVs. Each type of record (for example books and members) gets its own CSV file.</p>

  <div id="drop" tabindex="0" role="button" aria-label="Choose XML files to convert">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
      <path d="M12 16V4m0 0-4 4m4-4 4 4"/><path d="M4 16v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"/>
    </svg>
    <strong>Drag &amp; drop XML files here</strong>
    <span class="hint">or</span>
    <span class="btn">Choose files</span>
    <span class="hint">Up to <?= htmlspecialchars(ini_get('upload_max_filesize')) ?> per file</span>
    <input id="picker" type="file" accept=".xml,text/xml,application/xml" multiple hidden>
  </div>

  <ul id="jobs" aria-live="polite"></ul>

  <p class="note">Files are converted on this server and are not sent anywhere else. Converted files are deleted automatically after one hour, or right away when you click "Delete files".</p>
</main>

<script>
const MAX_BYTES = <?= (int)$maxBytes ?>;
const drop = document.getElementById('drop');
const picker = document.getElementById('picker');
const jobsEl = document.getElementById('jobs');
const queue = [];
let running = false;

drop.addEventListener('click', () => picker.click());
drop.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); picker.click(); } });
picker.addEventListener('change', () => { addFiles(picker.files); picker.value = ''; });

['dragenter', 'dragover'].forEach(t => drop.addEventListener(t, e => { e.preventDefault(); drop.classList.add('over'); }));
['dragleave', 'drop'].forEach(t => drop.addEventListener(t, e => { e.preventDefault(); drop.classList.remove('over'); }));
drop.addEventListener('drop', e => addFiles(e.dataTransfer.files));
// Stop the browser opening a file dropped just outside the zone.
window.addEventListener('dragover', e => e.preventDefault());
window.addEventListener('drop', e => e.preventDefault());

function addFiles(fileList) {
  for (const file of fileList) {
    const job = renderJob(file);
    if (!/\.xml$/i.test(file.name)) { fail(job, 'This is not an .xml file.'); continue; }
    if (MAX_BYTES > 0 && file.size > MAX_BYTES) { fail(job, `File is ${fmtSize(file.size)}; the limit is ${fmtSize(MAX_BYTES)}.`); continue; }
    queue.push({ file, job });
  }
  runQueue();
}

async function runQueue() {
  if (running) return;
  running = true;
  while (queue.length) {
    const { file, job } = queue.shift();
    try { showResult(job, await upload(file, job)); }
    catch (err) { fail(job, err.message); }
  }
  running = false;
}

function upload(file, job) {
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest();
    const form = new FormData();
    form.append('file', file);
    xhr.open('POST', 'convert.php');
    xhr.upload.onprogress = e => {
      if (!e.lengthComputable) return;
      const pct = Math.round(e.loaded / e.total * 100);
      job.bar.firstChild.style.width = pct + '%';
      job.status.textContent = `Uploading… ${pct}%`;
      if (e.loaded === e.total) {
        job.bar.classList.add('busy');
        job.status.textContent = 'Converting…';
      }
    };
    xhr.onload = () => {
      let data;
      try { data = JSON.parse(xhr.responseText); } catch { return reject(new Error(`Server error (${xhr.status}).`)); }
      xhr.status === 200 ? resolve(data) : reject(new Error(data.error || `Server error (${xhr.status}).`));
    };
    xhr.onerror = () => reject(new Error('Could not reach the server.'));
    xhr.send(form);
  });
}

function renderJob(file) {
  const li = document.createElement('li');
  li.className = 'job';
  li.innerHTML = `<div class="job-head"><span class="job-name"></span><span class="job-status">Waiting…</span></div>
                  <div class="bar"><div></div></div>`;
  li.querySelector('.job-name').textContent = `${file.name} (${fmtSize(file.size)})`;
  jobsEl.prepend(li);
  return { el: li, status: li.querySelector('.job-status'), bar: li.querySelector('.bar') };
}

function fail(job, message) {
  job.el.classList.add('error');
  job.bar.remove();
  job.status.textContent = 'Failed';
  const p = document.createElement('p');
  p.className = 'err-msg';
  p.textContent = message;
  job.el.append(p);
}

function showResult(job, data) {
  job.el.classList.add('done');
  job.bar.remove();
  const total = data.files.reduce((n, f) => n + f.count, 0);
  job.status.textContent = `Done · ${total.toLocaleString()} records`;

  const base = `download.php?id=${encodeURIComponent(data.id)}`;
  const table = document.createElement('table');
  for (const f of data.files) {
    const tr = table.insertRow();
    tr.insertCell().textContent = f.name;
    const count = tr.insertCell(); count.className = 'num';
    count.textContent = `${f.count.toLocaleString()} rows · ${fmtSize(f.size)}`;
    const act = tr.insertCell(); act.className = 'act';
    const a = document.createElement('a');
    a.href = `${base}&file=${encodeURIComponent(f.name)}`;
    a.textContent = 'Download';
    act.append(a);
  }
  job.el.append(table);

  const actions = document.createElement('div');
  actions.className = 'job-actions';
  if (data.files.length > 1) {
    const all = document.createElement('a');
    all.className = 'btn'; all.href = `${base}&all=1`; all.textContent = 'Download all (.zip)';
    actions.append(all);
  }
  const del = document.createElement('button');
  del.className = 'btn secondary'; del.textContent = 'Delete files';
  del.onclick = async () => {
    await fetch(`${base}&delete=1`, { method: 'POST' });
    job.el.remove();
  };
  actions.append(del);
  job.el.append(actions);
}

function fmtSize(bytes) {
  const units = ['B', 'KB', 'MB', 'GB'];
  let i = 0;
  while (bytes >= 1024 && i < units.length - 1) { bytes /= 1024; i++; }
  return `${bytes.toFixed(i && bytes < 10 ? 1 : 0)} ${units[i]}`;
}
</script>
</body>
</html>
