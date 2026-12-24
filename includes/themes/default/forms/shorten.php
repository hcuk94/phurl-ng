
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
