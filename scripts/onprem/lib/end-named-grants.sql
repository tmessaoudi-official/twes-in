-- SPDX-License-Identifier: AGPL-3.0-or-later
-- A support grant naming one operator (or naming one since deleted) is read by a release older than that column as open
-- to every operator. Before such a release runs on this schema again (twes take_back), each live or coming one is ended
-- now, as its owner would end it, and journalled the same way: the installation, not a person, as who ended it. Prints
-- how many were ended. Read by scripts/onprem/twes through psql, and by api/tests/Functional/EndNamedGrantsTest.php.
WITH ended AS (
    UPDATE support_grant
       SET ended_at = date_trunc('second', now() AT TIME ZONE 'UTC')
     WHERE ended_at IS NULL
       AND ends_at > now() AT TIME ZONE 'UTC'
       AND (operator_id IS NOT NULL OR operator_named)
    RETURNING id, company_id
), journalled AS (
    INSERT INTO audit_log (id, company_id, entity_type, entity_id, action, actor_user_id, changes, at, ip)
    SELECT gen_random_uuid(), company_id, 'support_grant', id, 'support_access.ended', NULL,
           '{"fields": ["endsAt"]}'::jsonb, date_trunc('second', now() AT TIME ZONE 'UTC'), NULL
      FROM ended
    RETURNING 1
)
SELECT count(*) FROM journalled;
