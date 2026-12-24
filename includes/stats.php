<?php
if (!defined('PHURL')) { http_response_code(404); exit; }
require_once __DIR__.'/config.php';
require_once __DIR__.'/functions.php';
db_connect();
$link=get_link($alias ?? '');
if (!$link || ($link['password']!=='' && (!is_login() || !hash_equals((string)$link['api'],(string)$_USER['apiKey'])))) {
    header('Cache-Control: no-store'); http_response_code(404); exit('Statistics unavailable or private. If you own this link, sign in and try again.');
}
$canManage=is_login() && hash_equals((string)$link['api'],(string)$_USER['apiKey']);
$summary=phurl_click_summary($link['code']);
$canonicalAlias=$link['alias']!=='' ? $link['alias'] : $link['code'];
$shortPath='/'.rawurlencode($canonicalAlias);
$shortUrl=rtrim(get_phurl_option('site_url'),'/').$shortPath;
?>
<section class="stats-panel" aria-labelledby="stats-title">
<h3 id="stats-title">Statistics for <a href="<?php echo htmlspecialchars($shortPath,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>"><?php echo htmlspecialchars($shortUrl,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></a></h3>
<?php if ($link['password'] !== ''): ?><p class="stats-note">This URL is password protected. Only its owner can view statistics.</p><?php endif; ?>
<p class="stats-destination"><strong>Long URL:</strong> <?php if (valid_destination($link['url'])): ?><a href="<?php echo htmlspecialchars($link['url'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>" rel="noreferrer noopener"><?php echo htmlspecialchars($link['url'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></a><?php else: ?><?php echo htmlspecialchars($link['url'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?><?php endif; ?></p>
<div id="dynamicdiv" data-alias="<?php echo htmlspecialchars($alias,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">
<div class="stats-card">
<p class="stats-total-label">Total clicks</p>
<p id="stats-total" aria-live="polite"><?php echo htmlspecialchars((string)$summary['clicks'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></p>
<p id="stats-empty"<?php if ($summary['clicks']>0): ?> hidden<?php endif; ?>>Not just yet. This URL has no clicks. Share it and the statistics will appear here.</p>
</div>
<div class="stats-card">
<h4>Regional statistics</h4>
<p class="stats-note">Location is not recorded for new clicks. Historical region data, when present, is shown below; no third-party chart services are used.</p>
<table id="stats-regions" class="stats-table">
<thead><tr><th scope="col">Region</th><th scope="col">Clicks</th><th scope="col">Share</th></tr></thead>
<tbody>
<?php if (!$summary['regions']): ?><tr><td colspan="3">No regional data yet.</td></tr><?php endif; ?>
<?php foreach ($summary['regions'] as $region): ?>
<tr>
<th scope="row"><?php echo htmlspecialchars($region['country'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></th>
<td><?php echo htmlspecialchars((string)$region['clicks'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></td>
<td><progress max="<?php echo htmlspecialchars((string)max(1,$summary['clicks']),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>" value="<?php echo htmlspecialchars((string)$region['clicks'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>" aria-label="<?php echo htmlspecialchars($region['country'].' share',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>"></progress></td>
</tr>
<?php endforeach; ?>
</tbody></table>
</div>
</div>
<?php if ($canManage): ?>
<div class="stats-card">
<h4>Update link expiry</h4>
<form method="post" action="/update_url.php">
<label for="expire-date">Expire at (UTC)</label>
<input id="expire-date" type="datetime-local" step="1" name="expire_date" value="<?php echo htmlspecialchars($link['expire_date']===null || $link['expire_date']==='0000-00-00 00:00:00' ? '' : str_replace(' ','T',$link['expire_date']),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>" aria-describedby="expire-help">
<p id="expire-help" class="stats-note">Leave blank to keep the link active indefinitely.</p>
<input type="hidden" name="csrf" value="<?php echo htmlspecialchars(csrf_token(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">
<input type="hidden" name="form" value="expire_date">
<input type="hidden" name="alias" value="<?php echo htmlspecialchars($alias,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">
<button type="submit">Save expiry</button>
</form>
</div>
<div class="stats-card">
<h4><?php echo $link['password']!=='' ? 'Update link password' : 'Set link password'; ?></h4>
<form method="post" action="/update_url.php">
<label for="link-password">Password</label>
<input id="link-password" type="password" name="password" minlength="12" maxlength="512" autocomplete="new-password" required>
<p class="stats-note">Password protection limits statistics to the link owner. A new password replaces any previous one.</p>
<input type="hidden" name="csrf" value="<?php echo htmlspecialchars(csrf_token(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">
<input type="hidden" name="form" value="url_password">
<input type="hidden" name="alias" value="<?php echo htmlspecialchars($alias,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">
<button type="submit">Save password</button>
</form>
<?php if ($link['password']!==''): ?>
<form method="post" action="/update_url.php">
<input type="hidden" name="csrf" value="<?php echo htmlspecialchars(csrf_token(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">
<input type="hidden" name="form" value="url_unprotect">
<input type="hidden" name="alias" value="<?php echo htmlspecialchars($alias,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">
<p><label><input type="checkbox" name="confirm" value="yes" required> I understand that anyone with this link will be able to visit it and view its statistics.</label></p>
<button type="submit">Remove password protection</button>
</form>
<?php endif; ?>
</div>
<?php endif; ?>
</section>
