
(() => {
    const input = document.getElementById('noteAttachment');
    const preview = document.getElementById('noteAttachmentPreview');
    const image = document.getElementById('noteAttachmentImage');
    const pdf = document.getElementById('noteAttachmentPdf');
    const name = document.getElementById('noteAttachmentName');
    const open = document.getElementById('noteAttachmentOpen');
    let currentUrl = null;

    if (!input) return;
    input.addEventListener('change', () => {
        const file = input.files && input.files[0];
        if (currentUrl) URL.revokeObjectURL(currentUrl);
        currentUrl = null;
        image.hidden = true;
        pdf.hidden = true;
        preview.hidden = !file;
        if (!file) return;

        if (file.size > 5 * 1024 * 1024) {
            alert('Ukuran berkas melebihi 5 MB. Silakan pilih berkas yang lebih kecil.');
            input.value = '';
            preview.hidden = true;
            return;
        }
        currentUrl = URL.createObjectURL(file);
        open.href = currentUrl;
        name.textContent = file.name;
        if (file.type.startsWith('image/')) {
            image.src = currentUrl;
            image.hidden = false;
        } else if (file.type === 'application/pdf' || file.name.toLowerCase().endsWith('.pdf')) {
            pdf.hidden = false;
        } else {
            alert('Format berkas tidak didukung. Gunakan JPG, JPEG, PNG, atau PDF.');
            input.value = '';
            preview.hidden = true;
        }
    });
})();
