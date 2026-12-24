<?php
require_once __DIR__.'/config.php';
require_once __DIR__.'/functions.php';
db_connect();
$alias = request_string($_GET['alias'] ?? '');
$link = get_link($alias);
if (!$link || ($link['password'] !== '' && (!is_login() || !hash_equals((string)$link['api'], (string)$_USER['apiKey'])))) {
    http_response_code(404);
    exit('Link not found.');
}
$total = db_fetch_assoc(db_query("SELECT COALESCE(SUM(clicks),0) AS clicks FROM ".DB_PREFIX."stats WHERE BINARY alias=?", [$link['code']]));
header('Cache-Control: no-store');
echo '<br><b>Clicks: </b>'.h($total['clicks']);
echo '<br><b>Regional statistics</b><table id="url_list">';
$result = db_query("SELECT country,SUM(clicks) AS clicks FROM ".DB_PREFIX."stats WHERE BINARY alias=? GROUP BY country ORDER BY clicks DESC LIMIT 5", [$link['code']]);
while ($row = db_fetch_assoc($result)) {
    echo '<tr><td>'.h($row['country']).'</td><td>'.h($row['clicks']).'</td></tr>';
}
echo '</table>';
