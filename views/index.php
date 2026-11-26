<div class="panel">
    <div class="panel-heading"><h3><?= lang('corral_cli_heading') ?></h3></div>
    <div class="panel-body">
        <p><?= lang('corral_cli_intro') ?></p>
        <?php foreach ($commands as $command) : ?>
            <pre><code><?= htmlspecialchars($command, ENT_QUOTES, 'UTF-8') ?></code></pre>
        <?php endforeach; ?>
    </div>
</div>
