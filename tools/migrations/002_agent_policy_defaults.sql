-- P3-1: agent policy default max_proposals_per_hour is 20 (VISUAL-SPEC §11), not the 60 baked into 001.
-- SQLite cannot cheaply ALTER a column default, and 001 already ran on existing databases, so the schema
-- default stays 60 and application code (sheetsCreateUser, sheetsSetAgentPolicy) always writes 20 on insert.
-- Data fix (idempotent, deliberately narrow): only seeded global rows that were never touched by an admin
-- (never updated, defaults otherwise, no agent_policy.set audit entry) move from 60 to 20. A policy an admin
-- explicitly set to 60 is left alone.
UPDATE agent_policies
   SET max_proposals_per_hour = 20
 WHERE max_proposals_per_hour = 60
   AND workbook_id IS NULL
   AND level = 'propose'
   AND allow_public_share = 0
   AND created_at = updated_at
   AND NOT EXISTS (
        SELECT 1 FROM audit_logs a
         WHERE a.entity_type = 'agent_policy' AND a.entity_id = agent_policies.id
   );
