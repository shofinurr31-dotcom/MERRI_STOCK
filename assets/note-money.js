/* Menampilkan harga dalam Rupiah saat mengetik tanpa mengubah angka transaksi. */
(() => {
    'use strict';
    const selector = 'input[name="price_per_piece[]"], input[name="negotiated_price_per_piece[]"], input[name="color_price_base_per_piece[]"]';
    const digits = value => String(value || '').replace(/\D/g, '');
    const display = value => {
        const raw = digits(value);
        return raw === '' ? '' : 'Rp' + Number(raw).toLocaleString('id-ID');
    };
    function formatInput(input) {
        const old = input.value;
        const caret = input.selectionStart ?? old.length;
        const digitsBefore = digits(old.slice(0, caret)).length;
        const formatted = display(old);
        if (old === formatted) return;
        input.value = formatted;
        if (document.activeElement === input) {
            let position = formatted.length;
            if (digitsBefore === 0) position = formatted ? 2 : 0;
            else {
                let found = 0;
                for (let index = 0; index < formatted.length; index++) {
                    if (/\d/.test(formatted[index]) && ++found === digitsBefore) {
                        position = index + 1;
                        break;
                    }
                }
            }
            input.setSelectionRange(position, position);
        }
    }
    // Event delegation juga berlaku untuk baris produk yang ditambahkan secara dinamis.
    document.addEventListener('input', event => {
        if (event.target.matches(selector) && !event.isComposing) formatInput(event.target);
    });
    document.addEventListener('focusout', event => {
        if (event.target.matches(selector)) formatInput(event.target);
    });
    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll(selector).forEach(formatInput);
        document.querySelectorAll('form').forEach(form => {
            if (!form.querySelector(selector)) return;
            form.addEventListener('submit', () => {
                form.querySelectorAll(selector).forEach(input => {
                    input.value = digits(input.value);
                });
            });
        });
    });
})();
