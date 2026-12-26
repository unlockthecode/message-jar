<script src="/assets/js/jar.js?v=<?= asset_v('/assets/js/jar.js') ?>" defer></script>
<div class="confirm-modal" id="confirm-modal" hidden>
    <div class="confirm-backdrop" data-confirm-cancel></div>
    <div class="confirm-box" role="dialog" aria-modal="true" aria-labelledby="confirm-title">
        <h3 id="confirm-title">Are you sure?</h3>
        <p id="confirm-message">This cannot be undone.</p>
        <div class="confirm-actions">
            <button type="button" class="link" data-confirm-cancel>Cancel</button>
            <button type="button" class="btn danger" data-confirm-ok>Delete</button>
        </div>
    </div>
</div>
</body>
</html>