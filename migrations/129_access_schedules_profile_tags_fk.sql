-- Migration: 129_access_schedules_profile_tags_fk.sql
-- Description: make access_schedules / profile_tags die with their profile (finding phlix-server-auth-012).
--
-- WHY: both tables store profile_id CHAR(36) NOT NULL with only a plain index,
-- while their 002-lineage siblings profile_settings and watch_history carry
-- FOREIGN KEY (profile_id) REFERENCES user_profiles(id) ON DELETE CASCADE.
-- UserProfileManager::delete() issues exactly one parent DELETE, so deleting a
-- profile left its access schedules and its tags behind FOREVER — dangling rows
-- the read paths never render but which survive id audits forever. The cure is
-- what the lineage already does everywhere else: referential integrity enforced
-- by the server, with ON DELETE CASCADE.
--
-- ORDER: prune first, constrain second. Adding the FK to a table that still
-- carries orphans would fail 1452 on the integrity check MySQL performs over
-- existing rows, so every dangling edge is deleted BEFORE its constraint is
-- added — the same prune-then-constrain shape as migrations 100 and 122.
--
-- IDEMPOTENCY (replay law): the prunes delete what no longer exists on replay
-- (zero-row no-ops); each ADD CONSTRAINT is guarded by an
-- INFORMATION_SCHEMA.TABLE_CONSTRAINTS count on its EXPLICIT name (122's law:
-- a duplicate constraint name raises 1826, which is NOT on the runner's
-- idempotent-error list, so the guard is load-bearing, not cosmetic).
--
-- SCOPE: exactly the two profile edges named in the finding. The 061 join
-- table profile_access_schedule is the documented UNUSED remnant (L-7 audit)
-- and stays untouched; active_streams (063) is the same shape but self-heals
-- via the 60s sweeper, so it is not in this class. Collation needs no
-- normalization here — migration 120 already converted both tables to
-- utf8mb4_unicode_ci, matching user_profiles.id. Index coverage needs no new
-- indexes: idx_profile (access_schedules) and the leftmost column of
-- uk_profile_tag (profile_tags) answer the FK columns.

SET @dbname = DATABASE();

-- (A) Prune schedules whose profile is gone.
DELETE s FROM access_schedules s
    LEFT JOIN user_profiles p ON s.profile_id = p.id
    WHERE p.id IS NULL;

-- (B) Prune tags whose profile is gone.
DELETE t FROM profile_tags t
    LEFT JOIN user_profiles p ON t.profile_id = p.id
    WHERE p.id IS NULL;

-- (C) access_schedules.profile_id -> user_profiles.id, CASCADE (a profile
-- delete takes its time windows with it).
SET @accessSchedulesProfileFkCount = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = @dbname AND TABLE_NAME = 'access_schedules'
      AND CONSTRAINT_NAME = 'fk_access_schedules_profile' AND CONSTRAINT_TYPE = 'FOREIGN KEY');
SET @addAccessSchedulesProfileFk = (SELECT IF(
    @accessSchedulesProfileFkCount = 0,
    'ALTER TABLE access_schedules ADD CONSTRAINT fk_access_schedules_profile FOREIGN KEY (profile_id) REFERENCES user_profiles(id) ON DELETE CASCADE',
    'SELECT 1'
));
PREPARE addAccessSchedulesProfileFk FROM @addAccessSchedulesProfileFk;
EXECUTE addAccessSchedulesProfileFk;
DEALLOCATE PREPARE addAccessSchedulesProfileFk;

-- (D) profile_tags.profile_id -> user_profiles.id, CASCADE (a profile delete
-- takes its content tags with it).
SET @profileTagsProfileFkCount = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = @dbname AND TABLE_NAME = 'profile_tags'
      AND CONSTRAINT_NAME = 'fk_profile_tags_profile' AND CONSTRAINT_TYPE = 'FOREIGN KEY');
SET @addProfileTagsProfileFk = (SELECT IF(
    @profileTagsProfileFkCount = 0,
    'ALTER TABLE profile_tags ADD CONSTRAINT fk_profile_tags_profile FOREIGN KEY (profile_id) REFERENCES user_profiles(id) ON DELETE CASCADE',
    'SELECT 1'
));
PREPARE addProfileTagsProfileFk FROM @addProfileTagsProfileFk;
EXECUTE addProfileTagsProfileFk;
DEALLOCATE PREPARE addProfileTagsProfileFk;
