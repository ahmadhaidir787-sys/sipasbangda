        </main>
    </div>
</div>

<script>
function toggleSidebarMenu() {
    const sb = document.getElementById('sidebar');
    const bd = document.getElementById('sidebarBackdrop');
    if (sb) {
        sb.classList.toggle('open');
        if (bd) bd.style.display = sb.classList.contains('open') ? 'block' : 'none';
    }
}

function toggleSmSubmenu() {
    const sm = document.getElementById('smSubmenu');
    const caret = document.getElementById('smCaret');
    if (sm) {
        if (sm.style.display === 'none' || sm.style.display === '') {
            sm.style.display = 'flex';
            if (caret) caret.textContent = '▼';
        } else {
            sm.style.display = 'none';
            if (caret) caret.textContent = '▶';
        }
    }
}

function toggleSkSubmenu() {
    const sk = document.getElementById('skSubmenu');
    const caret = document.getElementById('skCaret');
    if (sk) {
        if (sk.style.display === 'none' || sk.style.display === '') {
            sk.style.display = 'flex';
            if (caret) caret.textContent = '▼';
        } else {
            sk.style.display = 'none';
            if (caret) caret.textContent = '▶';
        }
    }
}

function toggleMonSubmenu() {
    const mon = document.getElementById('monSubmenu');
    const caret = document.getElementById('monCaret');
    if (mon) {
        if (mon.style.display === 'none' || mon.style.display === '') {
            mon.style.display = 'flex';
            if (caret) caret.textContent = '▼';
        } else {
            mon.style.display = 'none';
            if (caret) caret.textContent = '▶';
        }
    }
}
// Unduh dokumen lewat downloader bawaan browser (bukan download manager seperti IDM).
// Tautan ke file_download.php diambil dengan fetch() lalu disimpan sebagai blob, sehingga
// ekstensi download manager tidak ikut menangkap permintaan. Jika gagal, jatuh ke tautan biasa.
document.addEventListener('click', async function (ev) {
    const a = ev.target.closest('a[href*="file_download.php"]');
    if (!a || ev.defaultPrevented || ev.button !== 0 || ev.ctrlKey || ev.metaKey || ev.shiftKey || ev.altKey) return;
    if (!window.fetch || !window.URL || !URL.createObjectURL) return;
    ev.preventDefault();

    const label = a.textContent;
    a.style.pointerEvents = 'none';
    a.textContent = 'Mengunduh…';
    try {
        const res = await fetch(a.href, { credentials: 'same-origin' });
        if (!res.ok) {
            alert((await res.text()) || 'Dokumen tidak dapat diunduh.');
            return;
        }
        const cd = res.headers.get('Content-Disposition') || '';
        const m = cd.match(/filename\*?=(?:UTF-8'')?"?([^";]+)"?/i);
        const name = m ? decodeURIComponent(m[1]) : 'dokumen.pdf';
        const blob = await res.blob();
        const url = URL.createObjectURL(blob);
        const dl = document.createElement('a');
        dl.href = url;
        dl.download = name;
        document.body.appendChild(dl);
        dl.click();
        document.body.removeChild(dl);
        setTimeout(() => URL.revokeObjectURL(url), 10000);
    } catch (e) {
        window.location.href = a.href; // cadangan: unduh biasa
    } finally {
        a.textContent = label;
        a.style.pointerEvents = '';
    }
});
</script>
<script src="assets/searchable-select.js"></script>
</body>
</html>