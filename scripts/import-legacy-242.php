<?php
declare(strict_types=1);

// Data-only CLI; never load an old config.php or execute SQL from the input.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$includeDir = is_file(__DIR__.'/../includes/config.php') ? __DIR__.'/../includes' : '/var/www/html/includes';
require_once $includeDir.'/config.php';
require_once $includeDir.'/functions.php';

function importFail(string $message): never { throw new RuntimeException($message); }
function importQuery(PDO $pdo, string $sql, array $parameters = []): PDOStatement {
    $stmt=$pdo->prepare($sql);
    $stmt->execute($parameters);
    return $stmt;
}
function importNumber(mixed $value, int $maximum, string $description): int {
    if (!is_int($value) && !is_string($value)) { importFail('Invalid '.$description.'.'); }
    $s=(string)$value;
    if (!preg_match('/^(0|[1-9][0-9]*)$/D',$s) ||
        strlen($s)>strlen((string)$maximum) ||
        (strlen($s)===strlen((string)$maximum) && strcmp($s,(string)$maximum)>0)) {
        importFail('Invalid '.$description.'.');
    }
    return (int)$s;
}
function importKeys(array $row, array $required, array $optional=[]): bool {
    return !array_diff($required,array_keys($row)) && !array_diff(array_keys($row),array_merge($required,$optional));
}
function importDate(mixed $value, int $row): string {
    if (!is_string($value) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D',$value)) {
        importFail('Invalid historical date at input row '.$row.'.');
    }
    $date=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$value,new DateTimeZone('UTC'));
    if (!$date || $date->format('Y-m-d H:i:s')!==$value || $date->format('Y')<'1000') {
        importFail('Invalid or zero historical date at input row '.$row.'.');
    }
    return $value;
}
function importRead(): array {
    // Bound both memory and work, and accept NDJSON from stdin only.
    $limit=32*1024*1024;
    $raw=stream_get_contents(STDIN,$limit+1);
    if ($raw===false || strlen($raw)>$limit) { importFail('Input exceeds 32 MiB; split the export into smaller validated batches.'); }
    if (substr_count($raw,"\n")>10001) { importFail("Too many records in the input."); }
    $lines=explode("\n",rtrim($raw,"\r\n"));
    if (count($lines)<2 || count($lines)>10001) { importFail('Supply one metadata record and 1–10000 links per batch.'); }
    $header=json_decode(rtrim(array_shift($lines),"\r"),true,512,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);
    if (!is_array($header) || !importKeys($header,['format','last_number'],['site_title']) || $header['format']!=='phurl-2.4.2-data-v1') {
        importFail('Invalid 2.4.2 data export metadata.');
    }
    $next=importNumber($header['last_number'],PHP_INT_MAX-10000,'legacy sequence');
    $title=$header['site_title']??null;
    if (array_key_exists('site_title',$header) && (!is_string($title) || $title==='' || strlen($title)>200 ||
        preg_match('/[\x00-\x1f\x7f]/',$title))) { importFail('Invalid legacy site title.'); }
    $rows=[]; $ids=[]; $names=[];
    foreach ($lines as $index=>$line) {
        $position=$index+2;
        try { $row=json_decode(rtrim($line,"\r"),true,512,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING); }
        catch (JsonException $e) { importFail('Invalid JSON at input row '.$position.'.'); }
        if (!is_array($row) || !importKeys($row,['id','url','code','alias','date_added'])) { importFail('Unexpected fields at input row '.$position.'.'); }
        $id=importNumber($row['id'],4294967295,'legacy ID at row '.$position);
        if ($id===0 || isset($ids[$id])) { importFail('Duplicate or invalid legacy ID at input row '.$position.'.'); }
        $ids[$id]=true;
        if (!valid_destination($row['url'])) { importFail('Unsupported destination at input row '.$position.'.'); }
        if (!is_string($row['code']) || strlen($row['code'])>20 || !valid_alias($row['code']) ||
            !is_string($row['alias']) || ($row['alias']!=='' && !valid_alias($row['alias']))) {
            importFail('Invalid or reserved identifier at input row '.$position.'.');
        }
        foreach (array_unique(array_filter([$row['code'],$row['alias']],fn($v)=>$v!=='')) as $name) {
            $key='id:'.$name;
            if (isset($names[$key])) { importFail('Conflicting identifier within input at row '.$position.'.'); }
            $names[$key]=$position;
        }
        $row['date_added']=importDate($row['date_added'],$position);
        $row['position']=$position;
        $rows[]=$row;
    }
    return [$next,$title,$rows,$names];
}
function importRun(PDO $pdo, bool $apply, string $owner, bool $legacySettings, array $data): void {
    [$legacyNext,$title,$rows,$names]=$data;
    if ($legacySettings && $title===null) { importFail('Explicit legacy settings import requires a site_title in the metadata.'); }
    // Reject an uninitialized/historical target or nontransactional tables.
    foreach (['settings','users','urls','options'] as $suffix) {
        $table=DB_PREFIX.$suffix;
        $engine=importQuery($pdo,'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND BINARY TABLE_NAME=?',[$table])->fetchColumn();
        if ($engine!=='InnoDB') { importFail('Target is not a supported transactional Phurl-ng database.'); }
        if ((int)importQuery($pdo,'SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND BINARY EVENT_OBJECT_TABLE=?',[$table])->fetchColumn()!==0) {
            importFail('Unexpected trigger on target application table.');
        }
    }
    $columns=importQuery($pdo,"SELECT COLUMN_NAME,COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND BINARY TABLE_NAME=? AND COLUMN_NAME IN ('code','alias')",[DB_PREFIX.'urls'])->fetchAll(PDO::FETCH_KEY_PAIR);
    if (($columns['code']??'')!=='utf8mb4_bin' || ($columns['alias']??'')!=='utf8mb4_bin') { importFail('Target identifier collations do not match the current schema.'); }
    $pdo->beginTransaction();
    try {
        // Serialize with standard allocation. Operators must still stop other
        // application writers before importing, including other maintenance CLIs.
        $settings=importQuery($pdo,'SELECT last_number FROM '.DB_PREFIX.'settings FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN);
        if (count($settings)!==1) { importFail('Target sequence must have exactly one row.'); }
        $current=importNumber((string)$settings[0],PHP_INT_MAX-10000,'current sequence');
        $user=importQuery($pdo,'SELECT id,apiKey FROM '.DB_PREFIX.'users WHERE BINARY uname=? AND id<>1 AND suspended=\'0\' FOR UPDATE',[$owner])->fetch();
        if (!$user || !is_string($user['apiKey']) || strlen($user['apiKey'])!==32) {
            importFail('Target owner must be an existing active account, not the anonymous placeholder.');
        }
        $site=importQuery($pdo,'SELECT value FROM '.DB_PREFIX.'options WHERE `option`=\'site_url\'')->fetchColumn();
        if (!is_string($site) || !valid_site_origin($site)) { importFail('Configure a canonical HTTPS site origin before importing.'); }
        // Verified binary collations keep case-sensitive matches and let MariaDB use both indexes.
        // Never replace or revive a tombstone, even if its destination is empty.
        $collision=$pdo->prepare('SELECT id FROM '.DB_PREFIX.'urls WHERE code=? OR alias=? LIMIT 1');
        foreach ($names as $key=>$position) {
            $name=substr($key,3);
            $collision->execute([$name,$name]);
            if ($collision->fetchColumn()!==false) { importFail('Target identifier collision at input row '.$position.'. Nothing imported.'); }
            $collision->closeCursor();
        }
        $host=(string)parse_url($site,PHP_URL_HOST);
        foreach ($rows as $row) {
            if (strcasecmp((string)parse_url($row['url'],PHP_URL_HOST),$host)===0) {
                importFail('Destination points back to the target shortener at input row '.$row['position'].'.');
            }
        }
        $next=max($current,$legacyNext);
        // Preserve legacy allocation state without permitting an initial sequence
        // collision, including a code/alias scheduled for this import.
        for ($attempt=0;$attempt<=10000;$attempt++,$next++) {
            $code=generate_code($next);
            $collision->execute([$code,$code]);
            $taken=$collision->fetchColumn()!==false;
            $collision->closeCursor();
            if (!$taken && !isset($names['id:'.$code]) && valid_alias($code)) { break; }
        }
        if ($attempt>10000) { importFail('Unable to reserve a safe next sequence.'); }
        if ($legacySettings) {
            $options=importQuery($pdo,'SELECT `option` FROM '.DB_PREFIX.'options WHERE `option` IN (\'site_title\',\'shortcode_type\') FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN);
            if (count($options)!==2) { importFail('Required legacy settings are missing from the target.'); }
        }
        if (!$apply) {
            $pdo->rollBack();
            fwrite(STDOUT,'Dry run passed: '.count($rows).' link(s); no changes. Legacy title/consecutive mode '.($legacySettings?'selected':'not selected').".\n");
            return;
        }
        $insert=$pdo->prepare('INSERT INTO '.DB_PREFIX.'urls (url,code,alias,date_added,expire_date,password,ip,api) VALUES (?,?,?,?,NULL,\'\',\'\',?)');
        foreach ($rows as $row) { $insert->execute([$row['url'],$row['code'],$row['alias'],$row['date_added'],$user['apiKey']]); }
        importQuery($pdo,'UPDATE '.DB_PREFIX.'settings SET last_number=?',[$next]);
        if ($legacySettings) {
            importQuery($pdo,'UPDATE '.DB_PREFIX.'options SET value=? WHERE `option`=\'site_title\'',[$title]);
            importQuery($pdo,'UPDATE '.DB_PREFIX.'options SET value=\'c\' WHERE `option`=\'shortcode_type\'');
        }
        $pdo->commit();
        fwrite(STDOUT,'Imported '.count($rows)." link(s). Existing credentials and site origin unchanged.\n");
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
}

try {
    $args=array_slice($argv,1);
    $apply=($args[0]??'')==='--apply';
    if ((!$apply && ($args[0]??'')!=='--check') || count($args)<2 || count($args)>3 ||
        !preg_match('/^--owner=([A-Za-z0-9_.-]{1,45})$/D',$args[1],$owner) ||
        (count($args)===3 && $args[2]!=='--legacy-settings')) {
        importFail('Usage: php scripts/import-legacy-242.php --check|--apply --owner=USER [--legacy-settings] < export.ndjson');
    }
    $data=importRead();
    if (DB_USERNAME==='' || DB_PASSWORD==='' || strlen(DB_PREFIX.'settings')>64) { importFail('Set valid target connection settings.'); }
    $pdo=new PDO('mysql:host='.DB_HOSTNAME.';dbname='.DB_NAME.';charset=utf8mb4',DB_USERNAME,DB_PASSWORD,[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::MYSQL_ATTR_MULTI_STATEMENTS=>false,PDO::ATTR_TIMEOUT=>5
    ]);
    importRun($pdo,$apply,$owner[1],count($args)===3,$data);
} catch (JsonException $e) {
    fwrite(STDERR,"Invalid JSON export metadata. Nothing imported.\n"); exit(1);
} catch (PDOException $e) {
    fwrite(STDERR,"Database operation failed; transaction aborted. SQLSTATE ".(string)$e->getCode()."\n"); exit(1);
} catch (RuntimeException $e) {
    fwrite(STDERR,'Import refused: '.$e->getMessage()."\n"); exit(1);
}
