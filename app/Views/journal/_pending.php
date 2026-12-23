<?php
/** @var array{n:int,in:string,out:string} $pending — peringatan catatan yang belum dijurnal */
if ($pending['n'] > 0): ?>
<div class="alert alert-warn mt-2"><b><?= (int) $pending['n'] ?> catatan belum dijurnal</b> (masuk <?= e(money($pending['in'])) ?>, keluar <?= e(money($pending['out'])) ?>) karena rekening atau kategorinya belum punya akun, sehingga saldo di sini belum lengkap. <a href="<?= e(url('/journal/unmapped')) ?>">Lihat Belum Dipetakan</a>.</div>
<?php endif; ?>
