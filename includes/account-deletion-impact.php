<?php
declare(strict_types=1);

/**
 * Internal read-only impact snapshot for a future account deletion flow.
 *
 * $actorId MUST come from the authenticated browser session, never a form or
 * API token. The target may be self or another account for an active admin.
 * The result contains no identifiers, URLs, PII, credentials or auth grants.
 * Null is denial/unavailable (not zero affected links). This is NOT a
 * confirmation token or permission to delete; all checks must be repeated under
 * the mutation's transaction and locks. No HTTP route calls this helper yet.
 *
 * @return array{affected_links:int, last_active_admin:bool, ownership_conflict:bool}|null
 */
function account_deletion_impact(PDO $connection, int $actorId, int $targetId): ?array
{
    if ($actorId <= 1 || $targetId <= 1) {
        return null; // Missing/reserved account.
    }

    // The current owned-link UI uses the database collation for api=apiKey,
    // while some other ownership checks are byte-exact. Report any divergence
    // rather than suggesting an ambiguous account is safe to delete.
    // Neither expiry nor quarantine excludes a retained (non-tombstoned) link.
    // There is no owner index in schema v3, so bound the database work as well.
    $sql = 'SET STATEMENT max_statement_time=0.25 FOR SELECT '
        . '(SELECT COUNT(*) FROM '.DB_PREFIX.'urls l'
        . " WHERE l.api=target.apiKey AND l.url<>'') AS owned_links,"
        . '(SELECT COUNT(*) FROM '.DB_PREFIX.'urls l'
        . " WHERE BINARY l.api=BINARY target.apiKey AND l.url<>'') AS exact_links,"
        . "(target.type='a' AND target.suspended='0' AND "
        . "(SELECT COUNT(*) FROM ".DB_PREFIX."users WHERE id<>1 AND type='a' AND suspended='0')<=1) AS last_active_admin"
        . ' FROM '.DB_PREFIX.'users actor'
        . ' JOIN '.DB_PREFIX.'users target ON target.id=?'
        . " WHERE actor.id=? AND actor.suspended='0' AND actor.type IN ('n','a')"
        . " AND target.apiKey<>'' AND (actor.id=target.id OR actor.type='a')";
    try {
        $query = $connection->prepare($sql);
        if (!$query || !$query->bindValue(1, $targetId, PDO::PARAM_INT)
            || !$query->bindValue(2, $actorId, PDO::PARAM_INT) || !$query->execute()) {
            return null;
        }
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $owned = (int)$row['owned_links'];
        return [
            'affected_links' => $owned,
            'last_active_admin' => (bool)$row['last_active_admin'],
            'ownership_conflict' => $owned !== (int)$row['exact_links'],
        ];
    } catch (PDOException) {
        // Do not interpret a timeout/query error as an empty account.
        return null;
    }
}
