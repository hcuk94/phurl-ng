<?php
// No runtime map or GeoIP network calls. Only coarse existing aggregate counts.
function phurl_map_geometry(): array {
    static $geometry=null;
    if ($geometry!==null) { return $geometry; }
    try {
        $raw=file_get_contents(__DIR__.'/data/world-countries.json');
        $geometry=$raw!==false ? json_decode($raw,true,512,JSON_THROW_ON_ERROR) : [];
        if (!is_array($geometry)) { $geometry=[]; }
    } catch (JsonException $e) { $geometry=[]; }
    return $geometry;
}
function phurl_country_summary(string $code, bool $owner, array $summary): array {
    // Preserve the existing five-region public exposure. Only a signed-in
    // owner receives the complete coarse country aggregation.
    $rows=$owner ? db_query("SELECT UPPER(country) AS country,SUM(clicks) AS clicks FROM ".DB_PREFIX."stats WHERE BINARY alias=? AND country REGEXP '^[A-Za-z]{2}$' GROUP BY UPPER(country) ORDER BY country",[$code])->fetchAll(PDO::FETCH_ASSOC) : $summary['regions'];
    $counts=[];
    foreach ($rows as $row) {
        $country=strtoupper((string)$row['country']);
        if (!preg_match('/^[A-Z]{2}$/D',$country)) { continue; }
        $clicks=max(0,(int)$row['clicks']);
        $stored=$counts[$country]??0;
        $counts[$country]=$stored+min($clicks,max(0,$summary['clicks']-$stored));
    }
    ksort($counts);
    $result=[];
    foreach ($counts as $country=>$clicks) { $result[]=['code'=>$country,'clicks'=>$clicks]; }
    return $result;
}
function phurl_map_level(int $clicks, int $max): int {
    if ($clicks<=0 || $max<=0) { return 0; }
    return min(5,max(1,(int)ceil($clicks/$max*5)));
}
function phurl_pie_segments(array $summary): array {
    $total=max(0,(int)$summary['clicks']);
    if (!$total) { return []; }
    $segments=[]; $remaining=$total;
    foreach ($summary['regions'] as $region) {
        $clicks=min($remaining,max(0,(int)$region['clicks']));
        if (!$clicks) { continue; }
        $segments[]=['country'=>(string)$region['country'],'clicks'=>$clicks];
        $remaining-=$clicks;
    }
    if ($remaining>0) { $segments[]=['country'=>'Other regions','clicks'=>$remaining]; }
    return $segments;
}
