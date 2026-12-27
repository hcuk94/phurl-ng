<?php $consecutiveDefault=get_phurl_option('shortcode_type')==='c'; $classicV3=($activeTheme ?? 'default')==='default'; ?>
<div id="shorten">
    <img src="/includes/themes/default/enter-url-here.png" alt="Enter web address here">
    <h2 class="theme-shorten-heading">Create a short URL</h2>
    <label class="theme-url-label" for="url"><?php echo $classicV3 ? 'Paste a link to shorten:' : 'Enter web address (URL) here:'; ?></label>
    <?php if (PHURL_ALLOW_MAILTO): ?><p>HTTP, HTTPS or a single plain mailto address.</p><?php endif; ?>
    <form id="surlform" method="post" action="/api/create.php">
        <input type="hidden" name="csrf" value="<?php echo htmlspecialchars(csrf_token(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">
        <input type="hidden" name="response" value="html">
        <div id="url-box">
            <div id="input"><input type="text" name="url" id="url" aria-label="Web address to shorten" autocomplete="off" inputmode="url" required maxlength="4096"></div>
            <?php if (!$classicV3) include __DIR__.'/shorten-actions.php'; ?>
            <div class="clear"></div>
        </div>
        <details id="shorten-options"<?php if (($activeTheme ?? 'default') === 'classic-v2') echo ' open'; ?>>
            <summary id="show-options"><?php echo $classicV3 ? 'Customise' : 'Shortening options'; ?></summary>
            <fieldset class="shorten-choices">
                <legend>Short URL format</legend>
                <label class="shorten-choice"><input id="alias-short" type="radio" name="mode" data-mode="short" value="<?php echo $consecutiveDefault?'default':'short'; ?>"<?php if ($consecutiveDefault): ?> checked<?php endif; ?>> Consecutive (short)</label>
                <label class="shorten-choice"><input id="alias-long" type="radio" name="mode" data-mode="long" value="<?php echo $consecutiveDefault?'long':'default'; ?>"<?php if (!$consecutiveDefault): ?> checked<?php endif; ?>> Random (longer)</label>
                <label class="shorten-choice"><input id="alias-custom" type="radio" name="mode" data-mode="custom" value="custom"> Custom alias</label>
                <label class="custom-alias-label" for="custom-alias">Custom alias (only when Custom is selected)</label>
                <input type="text" id="custom-alias" name="a" maxlength="40" autocomplete="off" placeholder="my-link">
            </fieldset>
            <?php if (is_login()): ?>
            <fieldset class="shorten-choices shorten-protection">
                <legend>Optional link protection</legend>
                <label for="create-expiry">Expire at (UTC)</label>
                <input type="datetime-local" id="create-expiry" name="expire_date" step="1" aria-describedby="create-expiry-help">
                <small id="create-expiry-help">Leave blank for no expiry.</small>
                <label for="create-password">Link password</label>
                <input type="password" id="create-password" name="password" minlength="12" maxlength="512" autocomplete="new-password" aria-describedby="create-password-help">
                <small id="create-password-help">Leave blank for a public link. A password must be 12–512 bytes; it will not be shown after submission.</small>
            </fieldset>
            <?php endif; ?>
        </details>
        <?php if ($classicV3): ?><div id="classic-actions"><?php include __DIR__.'/shorten-actions.php'; ?></div><?php endif; ?>
    </form>
    <section id="shorten-result" aria-live="polite" hidden>
    <h3>Short URL has been created!</h3>
    <p>Original address: <span id="result-original"></span> (<span id="result-original-length"></span> characters)</p>
    <p>Short URL: <a id="result-short"></a> (<span id="result-short-length"></span> characters)</p>
    <button type="button" id="copy-short">Copy short URL</button> <span id="copy-message" role="status"></span>
    <div class="short-qr"><button type="button" id="result-qr-toggle" class="short-qr-toggle" aria-expanded="false" aria-controls="result-qr-image" hidden>Show QR code</button>
<canvas id="result-qr-image" role="img" aria-label="QR code of the short URL" hidden></canvas><span id="result-qr-message" role="status"></span></div>
    </section>
</div>

<?php
// The bookmarklet navigates to the configured HTTPS origin with a fragment.
// A fragment stays in the browser and never triggers a server-side creation.
// The user reviews the prefilled destination and submits the usual CSRF form.
$bookmarkletOrigin = json_encode(rtrim(get_phurl_option('site_url'),'/'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
$bookmarklet = "javascript:(function(){location.href=".$bookmarkletOrigin."+'/#phurl-url='+encodeURIComponent(location.href);})();";
$bookmarkletCustom = "javascript:(function(){location.href=".$bookmarkletOrigin."+'/#phurl-url='+encodeURIComponent(location.href)+'&phurl-custom=1';})();";
?>
<?php if ($classicV3): ?><details id="bookmarklets"><summary>Browser bookmarklets</summary><?php else: ?><div id="bookmarklets"><h3>Browser bookmarklets</h3><?php endif; ?>
<p>Drag a link to your bookmarks bar, then use it on another web page to prepare a short URL. Review the address before creating the link.</p>
<ul>
<li><a href="<?php echo htmlspecialchars($bookmarklet, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Shorten the current page</a></li>
<li><a href="<?php echo htmlspecialchars($bookmarkletCustom, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Shorten with a custom alias</a></li>
</ul>
<?php if ($classicV3): ?></details><?php else: ?></div><?php endif; ?>
