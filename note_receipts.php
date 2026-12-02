<?php
require_once 'includes/auth.php';
require_role('warehouse');
flash('Nota dari Owner sekarang otomatis membuat permintaan barang. Gudang dapat langsung memantau kebutuhan melalui menu Pemeriksaan Kebutuhan Barang.', 'success');
redirect('requests.php');
