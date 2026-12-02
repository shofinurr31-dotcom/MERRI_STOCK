
(() => {
    const fileInput = document.getElementById('noteAttachment');
    const tokenInput = document.getElementById('ocrScanToken');
    const readButton = document.getElementById('runOcr');
    const applyButton = document.getElementById('applyOcr');
    const notice = document.getElementById('ocrScanNotice');
    const resultBox = document.getElementById('ocrScanResults');
    const resultSummary = document.getElementById('ocrResultSummary');
    const form = fileInput && fileInput.closest('form');
    if (!fileInput || !form || !readButton) return;
    let current = null;
    const showNotice = (message, isError = false) => {
        notice.hidden = false;
        notice.textContent = message;
        notice.classList.toggle('error', isError);
    };
    fileInput.addEventListener('change', () => {
        current = null;
        tokenInput.value = '';
        resultBox.hidden = true;
        notice.hidden = true;
    });
    readButton.addEventListener('click', async () => {
        if (!fileInput.files.length) {
            showNotice('Pilih foto atau PDF nota terlebih dahulu.', true);
            return;
        }
        const payload = new FormData();
        payload.append('csrf', form.querySelector('input[name="csrf"]').value);
        payload.append('attachment', fileInput.files[0]);
        readButton.disabled = true;
        readButton.textContent = 'Sedang membaca nota…';
        resultBox.hidden = true;
        try {
            const response = await fetch('ocr_scan.php', {method: 'POST', body: payload, credentials: 'same-origin'});
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'OCR belum dapat dijalankan.');
            current = data;
            tokenInput.value = data.scan_token || '';
            const extracted = data.extracted || {};
            const lines = [
                ['Nomor Nota', extracted.document_number || '(tidak terbaca)'],
                ['Tanggal Nota', extracted.document_date || '(tidak terbaca)'],
                ['Nama Klien', extracted.client_name || '(tidak terbaca)']
            ];
            const items = Array.isArray(extracted.items) ? extracted.items : [];
            items.forEach((item, i) => lines.push([
                'Produk ' + (i+1), (item.product_name || item.product_code || '(tidak terbaca)') +
                    ' — ' + (item.quantity || '?') + ' ' + (item.unit || 'PCS') +
                    (item.product_id ? '' : ' (pilih produk manual)')
            ]));
            resultSummary.replaceChildren();
            lines.forEach(([key, value]) => {
                const row = document.createElement('div');
                row.className = 'ocr-scan-result-line';
                const label = document.createElement('strong');
                label.textContent = key;
                const detail = document.createElement('span');
                detail.textContent = String(value);
                row.append(label, detail);
                resultSummary.appendChild(row);
            });
            resultBox.hidden = false;
            showNotice(data.message);
        } catch (error) {
            current = null;
            tokenInput.value = '';
            showNotice(error.message || 'Tidak dapat terhubung ke OCR. Isi nota secara manual.', true);
        } finally {
            readButton.disabled = false;
            readButton.textContent = 'Baca Nota dengan OCR';
        }
    });
    applyButton.addEventListener('click', () => {
        if (!current) return;
        const data = current.extracted || {};
        const setValue = (name, value) => {
            const input = form.querySelector('[name="' + name + '"]');
            if (input && value) input.value = value;
        };
        setValue('note_number', data.document_number);
        setValue('client_name', data.client_name);
        setValue('note_date', data.document_date);
        const items = Array.isArray(data.items) ? data.items : [];
        const box = document.getElementById('items');
        if (items.length) {
            const row = box.querySelector('.note-item');
            box.replaceChildren(row);
            items.forEach((item, index) => {
                if (index > 0) window.addItem();
                const itemRow = box.children[index];
                const selection = itemRow.querySelector('select[name="product_id[]"]');
                const quantity = itemRow.querySelector('input[name="quantity[]"]');
                selection.value = item.product_id ? String(item.product_id) : '';
                if (selection.selectedIndex < 0) selection.selectedIndex = 0;
                quantity.value = item.quantity || '';
            });
        }
        showNotice(current.mode === 'simulation'
            ? 'Data contoh simulasi dimasukkan ke form. Ganti sesuai nota asli, pilih produk, lalu periksa semua isian sebelum menyimpan.'
            : 'Hasil OCR dimasukkan ke form. Cocokkan dengan nota asli dan perbaiki jika diperlukan.');
    });
})();
