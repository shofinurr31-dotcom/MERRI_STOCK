

function addItem() {
    const box = document.getElementById('items');
    const original = box.querySelector('.note-item');
    const row = original.cloneNode(true);
    row.querySelectorAll('input').forEach(input => {
        if (input.name === 'color_extra_per_piece[]') input.value = '0';
        else input.value = '';
    });
    row.querySelectorAll('select').forEach(select => select.selectedIndex = 0);
    const preview = row.querySelector('.note-price-preview');
    if (preview) preview.textContent = 'Pilih produk dan isi jumlah serta harga untuk melihat konversi dan total.';
    box.appendChild(row);
}

document.addEventListener('input', event => {
    if (event.target.closest('.note-item')) {
        updateNoteItem(event.target.closest('.note-item'));
        updateNoteGrandTotal();
    }
});
document.addEventListener('change', event => {
    if (event.target.closest('.note-item')) {
        updateNoteItem(event.target.closest('.note-item'));
        updateNoteGrandTotal();
    }
});

function updateNoteItem(row) {
    const select = row.querySelector('select[name="product_id[]"]');
    const option = select && select.selectedOptions[0];
    const quantity = parseInt(row.querySelector('input[name="quantity[]"]').value || '0', 10);
    const price = parseFloat((row.querySelector('input[name="price_per_piece[]"]').value || '0').replace(/\./g,'').replace(',','.'));
    const extra = parseFloat((row.querySelector('input[name="color_extra_per_piece[]"]').value || '0').replace(/\./g,'').replace(',','.'));
    const preview = row.querySelector('.note-price-preview');
    if (!option || !option.value) {
        preview.textContent = 'Pilih produk dan isi jumlah serta harga untuk melihat konversi dan total.';
        return;
    }
    const isKanstein = option.dataset.type === 'Kanstein';
    const ratio = parseFloat(isKanstein ? option.dataset.m1 : option.dataset.m2);
    const unit = isKanstein ? 'M¹' : 'M²';
    const colors = row.querySelectorAll('select[name="head_color[]"],select[name="body_color[]"]');
    colors.forEach(el => {
        const label = el.closest('label');
        if (label) label.hidden = isKanstein;
        if (isKanstein) el.value = '';
    });
    if (!ratio || ratio <= 0) {
        preview.textContent = 'Konversi produk belum diatur di Master Data Produk.';
        return;
    }
    if (!quantity || !price || price < 0 || !Number.isFinite(price)) {
        preview.textContent = 'Isi jumlah dan harga per PCS untuk melihat perhitungan.';
        return;
    }
    const area = quantity / ratio;
    const unitPrice = (price + (Number.isFinite(extra) ? extra : 0)) * ratio;
    const total = quantity * (price + (Number.isFinite(extra) ? extra : 0));
    const money = value => 'Rp' + Math.round(value).toLocaleString('id-ID');
    preview.textContent = `${quantity.toLocaleString('id-ID')} PCS ≈ ${area.toLocaleString('id-ID',{minimumFractionDigits:0,maximumFractionDigits:2})} ${unit} × ${money(unitPrice)}/${unit} = ${money(total)} (harga dasar ${money(price)}/PCS${extra > 0 ? ', tambahan warna '+money(extra)+'/PCS' : ''})`;
    updateNoteGrandTotal();
}
function updateNoteGrandTotal() {
    let total = 0;
    document.querySelectorAll('.note-item').forEach(row => {
        const qty = parseInt(row.querySelector('input[name="quantity[]"]').value || '0', 10);
        const price = parseFloat((row.querySelector('input[name="price_per_piece[]"]').value || '0').replace(/\./g,'').replace(',','.')) || 0;
        const extra = parseFloat((row.querySelector('input[name="color_extra_per_piece[]"]').value || '0').replace(/\./g,'').replace(',','.')) || 0;
        total += qty * (price + extra);
    });
    const money = 'Rp' + Math.round(total).toLocaleString('id-ID');
    const totalEl = document.getElementById('noteGrandTotal');
    const wordsEl = document.getElementById('noteGrandTotalWords');
    if (totalEl) totalEl.textContent = money;
    if (wordsEl) wordsEl.textContent = 'Terbilang: ' + terbilang(Math.round(total)) + ' rupiah';
}
function terbilang(n) {
    const angka = ['', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam', 'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas'];
    n = Math.floor(Math.abs(n));
    if (n < 12) return angka[n] || '';
    if (n < 20) return terbilang(n - 10) + ' belas';
    if (n < 100) return terbilang(Math.floor(n/10)) + ' puluh ' + terbilang(n%10);
    if (n < 200) return 'seratus ' + terbilang(n-100);
    if (n < 1000) return terbilang(Math.floor(n/100)) + ' ratus ' + terbilang(n%100);
    if (n < 2000) return 'seribu ' + terbilang(n-1000);
    if (n < 1000000) return terbilang(Math.floor(n/1000)) + ' ribu ' + terbilang(n%1000);
    if (n < 1000000000) return terbilang(Math.floor(n/1000000)) + ' juta ' + terbilang(n%1000000);
    if (n < 1000000000000) return terbilang(Math.floor(n/1000000000)) + ' miliar ' + terbilang(n%1000000000);
    return 'jumlah terlalu besar';
}
document.querySelectorAll('.note-item').forEach(updateNoteItem);
updateNoteGrandTotal();

