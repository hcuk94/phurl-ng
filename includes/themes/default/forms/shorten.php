
<div id="shorten">
	<img src="<?php echo h(get_phurl_option('theme_path')); ?>enter-url-here.png" alt="Enter web address here" />
<form id="surlform">	
<div id="url-box">
		<div id="input"><input type="text" id="url" aria-label="Web address to shorten" autocomplete="off" /></div>
		<button id="button">Shorten</button>
		<button type="button" id="hbutton">View Stats</button>
		<div class="clear"></div>
	</div>
</form>
<section id="shorten-result" aria-live="polite" hidden>
<h3>Short URL has been created!</h3>
<p>Original address: <span id="result-original"></span> (<span id="result-original-length"></span> characters)</p>
<p>Short URL: <a id="result-short"></a> (<span id="result-short-length"></span> characters)</p>
<button type="button" id="copy-short">Copy short URL</button> <span id="copy-message" role="status"></span>
</section>
	
	<button type="button" id="show-options" aria-expanded="false" aria-controls="shorten-options">[+] Show Shortening Options</button>
	<div id="shorten-options" hidden>
		<table>
            <tr><td><label for="alias-default">Site default</label></td><td><input id="alias-default" type="radio" name="alias-type" value="default" checked /></td></tr>
			<tr>
				<td><label for="alias-short">Consecutive (Short)</label></td>
				<td><input id="alias-short" type="radio" name="alias-type" value="short" /></td>
			</tr>
			<tr>
				<td><label for="alias-long">Random (Longer)</label></td>
				<td><input id="alias-long" type="radio" name="alias-type" value="long" /></td>
			</tr>
			<tr>
				<td><label for="alias-custom">Custom</label></td>
				<td><input id="alias-custom" type="radio" name="alias-type" value="custom" /> <input type="text" id="custom-alias" maxlength="40" aria-label="Custom alias" disabled /></td>
			</tr>
		</table>
	</div>
</div>

<?php
// The bookmarklet navigates to the configured HTTPS origin with a fragment.
// A fragment stays in the browser and never triggers a server-side creation.
// The user reviews the prefilled destination and submits the usual CSRF form.
$bookmarkletOrigin = json_encode(rtrim(get_phurl_option('site_url'),'/'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
$bookmarklet = "javascript:(function(){location.href=".$bookmarkletOrigin."+'/#phurl-url='+encodeURIComponent(location.href);})();";
$bookmarkletCustom = "javascript:(function(){location.href=".$bookmarkletOrigin."+'/#phurl-url='+encodeURIComponent(location.href)+'&phurl-custom=1';})();";
?>
<div id="bookmarklets">
<h3>Browser bookmarklets</h3>
<p>Drag a link to your bookmarks bar, then use it on another web page to prepare a short URL. Review the address before creating the link.</p>
<ul>
<li><a href="<?php echo htmlspecialchars($bookmarklet, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Shorten the current page</a></li>
<li><a href="<?php echo htmlspecialchars($bookmarkletCustom, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Shorten with a custom alias</a></li>
</ul>
</div>
