<?php
$popupMessages = $popupMessages ?? [];
$popupType = $popupType ?? 'error';

if (!empty($popupMessages)):
?>
<div class="popup-overlay" id="popupOverlay">
    <div class="popup-box popup-<?php echo htmlspecialchars($popupType); ?>" role="alertdialog" aria-modal="true">
        <h3><?php echo $popupType === 'success' ? 'Success' : 'Error'; ?></h3>
        <ul>
            <?php foreach ($popupMessages as $m): ?>
                <li><?php echo htmlspecialchars($m); ?></li>
            <?php endforeach; ?>
        </ul>
        <button type="button" id="popupClose">OK</button>
    </div>
</div>

<script>
(function () {
    var overlay = document.getElementById('popupOverlay');
    function close() { overlay.remove(); }
    document.getElementById('popupClose').addEventListener('click', close);
    overlay.addEventListener('click', function (e) { if (e.target === overlay) close(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
    document.getElementById('popupClose').focus();
})();
</script>
<?php endif; ?>