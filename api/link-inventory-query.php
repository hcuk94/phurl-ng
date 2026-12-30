<?php
declare(strict_types=1);

// Internal read-only query helper; not a public HTTP route.
// Return null on a database failure, never a DB diagnostic or a partial list.
function inventory_select(PDO $connection, string $owner, string $cursor, string $query, int $limit): ?array {
    // code is unique and binary-collated. A cursor is only a lower bound,
    // not a lookup of another owner's row; no global IDs are exposed.
    // No destination or hash is selected. Expired/policy-blocked records
    // are inventory, not a claim that the redirect is available.
    // Baseline lacks an owner index: bound execution time as well as rows.
    $sql = "SET STATEMENT max_statement_time=0.25 FOR SELECT code,alias,date_added,expire_date,(password<>'') AS password_protected FROM ".DB_PREFIX."urls WHERE BINARY api=? AND url<>'' AND code>?";
    $params = [$owner,$cursor];
    if ($query !== '') {
        $prefix = str_replace('_','=_',$query).'%';
        $sql .= " AND (code LIKE ? ESCAPE '=' OR alias LIKE ? ESCAPE '=')";
        $params[] = $prefix;
        $params[] = $prefix;
    }
    $sql .= " ORDER BY code ASC LIMIT ?";
    $params[] = $limit+1;
    try {
        $statement = $connection->prepare($sql);
        if (!$statement) { return null; }
        foreach ($params as $index=>$value) {
            if (!$statement->bindValue($index+1,$value,is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR)) { return null; }
        }
        if (!$statement->execute()) { return null; }
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException) {
        return null;
    }
}
