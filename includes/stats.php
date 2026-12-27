<?php
if (!defined('PHURL')) { http_response_code(404); exit; }
require_once __DIR__.'/config.php';
require_once __DIR__.'/functions.php';
require_once __DIR__.'/stats-geography.php';
db_connect();
$link=get_link($alias ?? '');
if (!$link || ($link['password']!=='' && (!is_login() || !hash_equals((string)$link['api'],(string)$_USER['apiKey'])))) {
    header('Cache-Control: no-store'); http_response_code(404); exit('Statistics unavailable or private. If you own this link, sign in and try again.');
}
$canManage=is_login() && hash_equals((string)$link['api'],(string)$_USER['apiKey']);
$summary=phurl_click_summary($link['code']);
$geography=phurl_country_summary($link['code'],$canManage,$summary);
$countryEnabled=phurl_country_attribution_enabled();
// Keep useful recorded geography visible, but never render an empty regional
// dashboard on installations where country collection is unavailable.
$showGeography=$countryEnabled || $geography!==[];
$countryCounts=$showGeography ? array_column($geography,'clicks','code') : [];
$mapGeometry=$showGeography ? phurl_map_geometry() : [];
$mapMax=0;
foreach ($mapGeometry as $shape) { $mapMax=max($mapMax,$countryCounts[$shape['code']]??0); }
$segments=$showGeography ? phurl_pie_segments($summary) : [];
$canonicalAlias=$link['alias']!=='' ? $link['alias'] : $link['code'];
$shortPath='/'.rawurlencode($canonicalAlias);
$shortUrl=rtrim(get_phurl_option('site_url'),'/').$shortPath;
?>
<section class="stats-panel" aria-labelledby="stats-title">
<h3 id="stats-title">Statistics for <a href="<?php echo htmlspecialchars($shortPath,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>"><?php echo htmlspecialchars($shortUrl,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></a></h3>
<div class="stats-copy">
<label for="stats-copy-url">Short URL:</label>
<input id="stats-copy-url" type="text" readonly value="<?php echo htmlspecialchars($shortUrl,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">
<button id="stats-copy-short" type="button" hidden>Copy short URL</button>
<span id="stats-copy-message" role="status"></span>
</div>
<div class="short-qr"><button type="button" id="stats-qr-toggle" class="short-qr-toggle" aria-expanded="false" aria-controls="stats-qr-image" hidden>Show QR code</button>
<canvas id="stats-qr-image" role="img" aria-label="QR code of the short URL" hidden></canvas><span id="stats-qr-message" role="status"></span></div>
<?php if ($link['password'] !== ''): ?><p class="stats-note">This URL is password protected. Only its owner can view statistics.</p><?php endif; ?>
<p class="stats-destination"><strong>Long URL:</strong> <?php if (valid_destination($link['url'])): ?><a href="<?php echo htmlspecialchars($link['url'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>" rel="noreferrer noopener"><?php echo htmlspecialchars($link['url'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></a><?php else: ?><?php echo htmlspecialchars($link['url'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?><?php endif; ?></p>
<div id="dynamicdiv" data-alias="<?php echo htmlspecialchars($alias,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">
<div class="stats-card">
<p class="stats-total-label">Total clicks</p>
<p id="stats-total" aria-live="polite"><?php echo htmlspecialchars((string)$summary['clicks'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></p>
<p id="stats-empty"<?php if ($summary['clicks']>0): ?> hidden<?php endif; ?>>Not just yet. This URL has no clicks. Share it and the statistics will appear here.</p>
</div>
<?php if ($showGeography): ?>
<div class="stats-card" id="stats-geography">
<h4>Regional statistics</h4>
<p class="stats-note"><?php if ($countryEnabled): ?>New clicks may include a coarse country estimate; unavailable locations remain Unknown.<?php else: ?>Recorded historical country estimates only; new clicks do not currently include country estimates.<?php endif; ?> Estimates do not identify a person or precise location.</p>
<p class="stats-note">Optional offline country datasets: <a href="https://db-ip.com/" rel="noreferrer">IP geolocation by DB-IP</a> and <a href="https://www.maxmind.com/" rel="noreferrer">GeoLite2 data created by MaxMind</a>.</p>
<?php if ($mapGeometry): ?>
<figure id="stats-map-panel" class="stats-figure">
<figcaption><strong>World map</strong> <span id="stats-map-scope"><?php echo $canManage ? '(all recorded countries)' : '(top listed countries)'; ?></span></figcaption>
<svg id="stats-world-map" viewBox="0 0 720 360" role="img" aria-labelledby="stats-map-title" xmlns="http://www.w3.org/2000/svg">
<title id="stats-map-title">Country-level click intensity; exact listed counts in the tables below</title>
<?php foreach ($mapGeometry as $shape):
    $mapped=max(0,(int)($countryCounts[$shape['code']]??0)); $level=phurl_map_level($mapped,$mapMax);
?>
<path class="stats-map-shape stats-map-<?php echo htmlspecialchars((string)$level,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>" data-country="<?php echo htmlspecialchars((string)$shape['code'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>" data-name="<?php echo htmlspecialchars((string)$shape['name'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>" d="<?php echo htmlspecialchars((string)$shape['d'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>"><title><?php echo htmlspecialchars((string)$shape['name'].': '.$mapped.' clicks',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></title></path>
<?php endforeach; ?>
</svg>
<div class="stats-map-legend" aria-hidden="true"><span>No recorded clicks</span><?php for ($level=0;$level<=5;$level++): ?><i class="stats-map-<?php echo htmlspecialchars((string)$level,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>"></i><?php endfor; ?><span>Relative intensity</span></div>
<p id="stats-map-empty" class="stats-note"<?php if ($mapMax>0): ?> hidden<?php endif; ?>>No mappable country data yet. Unknown locations are not placed on the map.</p>
<p class="stats-note">Natural Earth 1:110m overview; small territories may not be shown. Map boundaries are illustrative.</p>
<?php if ($canManage): ?>
<details id="stats-country-details">
<summary>All recorded country counts</summary>
<table class="stats-table"><thead><tr><th scope="col">Country code</th><th scope="col">Clicks</th></tr></thead>
<tbody id="stats-countries">
<?php if (!$geography): ?><tr><td colspan="2">No country data yet.</td></tr><?php endif; ?>
<?php foreach ($geography as $country): ?><tr><th scope="row"><?php echo htmlspecialchars($country['code'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></th><td><?php echo htmlspecialchars((string)$country['clicks'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></td></tr><?php endforeach; ?>
</tbody></table>
</details>
<?php endif; ?>
</figure>
<?php endif; ?>
<figure id="stats-pie-panel" class="stats-figure">
<figcaption><strong>Click share</strong></figcaption>
<svg id="stats-pie" viewBox="0 0 120 120" role="img" aria-label="Share of clicks by listed region" xmlns="http://www.w3.org/2000/svg">
<circle class="stats-pie-background" cx="60" cy="60" r="42"/>
<?php $offset=0; foreach ($segments as $index=>$segment): $size=$segment['clicks'] / max(1,$summary['clicks']) * 100; $start=$offset; $offset+=$size; ?>
<circle class="stats-pie-slice stats-pie-<?php echo htmlspecialchars((string)$index,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>" cx="60" cy="60" r="42" pathLength="100" stroke-dasharray="<?php echo htmlspecialchars(sprintf('%.6F %.6F',$size,max(0,100-$size)),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>" stroke-dashoffset="<?php echo htmlspecialchars(sprintf('%.6F',-$start),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>" transform="rotate(-90 60 60)"><title><?php echo htmlspecialchars($segment['country'].': '.$segment['clicks'].' clicks',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></title></circle>
<?php endforeach; ?>
</svg>
<ul id="stats-pie-legend" class="stats-pie-legend">
<?php foreach ($segments as $index=>$segment): ?><li><i class="stats-pie-key stats-pie-<?php echo htmlspecialchars((string)$index,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>"></i> <?php echo htmlspecialchars($segment['country'].': '.$segment['clicks'].' clicks',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></li><?php endforeach; ?>
</ul>
<p id="stats-pie-empty" class="stats-note"<?php if ($segments): ?> hidden<?php endif; ?>>No clicks to chart yet.</p>
</figure>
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
<?php endif; ?>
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
