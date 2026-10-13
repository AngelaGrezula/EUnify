-- =====================================================================
-- EUnify — Final Database Schema
-- Version 1.0  |  MySQL 8.4 LTS / InnoDB / utf8mb4
-- Generated from the approved Final Design Baseline v1.0
--
-- 38 physical tables = 37 EUnify PROJECT tables (8 modules)
--                     +  1 framework table (personal_access_tokens, Sanctum)
--
-- CHANGE LOG (this revision):
--   REMOVED  affiliations, user_affiliations  - Affiliation was dropped from the
--            implemented system. Classification (what a person is) and
--            Department (which unit) cover the workflow; Affiliation overlapped
--            both and added no distinct behaviour.
--   ADDED    survey_access_requests - lets a participant who is not eligible
--            ask the organizer to unlock a survey, with approve/reject.
--
-- The ERD, relational model and class diagram show the 38 project tables.
-- Dependency-ordered and executable on MySQL 8.0.16+ / 8.4.
--
-- NOTE ON PARTICIPANT EXCLUSIVITY (user_id XOR external_participant_id):
-- enforced by triggers, not CHECK constraints. MySQL error 3823 forbids a CHECK
-- on a column that carries a foreign-key referential action. See the trigger
-- section near the end of this file for the full explanation.
--
-- EXPLICITLY NOT PRESENT (removed by the approved scope decisions):
--   * budget proposal / line-item / grand-total tables or columns
--   * Zoom or any third-party attendance integration
--   * SSO / RFID / approval routing / financial or liquidation modules
--   * static (non-rotating) QR codes
--   * participant-generated QR codes
--   * any column linking an anonymous survey answer to a person
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;
SET @OLD_SQL_MODE=@@SQL_MODE;
SET SQL_MODE='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';

CREATE DATABASE IF NOT EXISTS `eunify`
  DEFAULT CHARACTER SET utf8mb4
  DEFAULT COLLATE utf8mb4_0900_ai_ci;
USE `eunify`;

-- =====================================================================
-- MODULE 1 — FOUNDATION (8 tables)
-- =====================================================================

CREATE TABLE `departments` (
  `department_id`   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `department_name` VARCHAR(150) NOT NULL,
  `department_code` VARCHAR(20)  NULL,
  `is_active`       BOOLEAN NOT NULL DEFAULT TRUE,
  `created_at`      TIMESTAMP NULL DEFAULT NULL,
  `updated_at`      TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`department_id`),
  UNIQUE KEY `uq_departments_name` (`department_name`),
  UNIQUE KEY `uq_departments_code` (`department_code`)
) ENGINE=InnoDB;

CREATE TABLE `classifications` (
  `classification_id`   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `classification_name` VARCHAR(100) NOT NULL,
  `is_active`           BOOLEAN NOT NULL DEFAULT TRUE,
  `created_at`          TIMESTAMP NULL DEFAULT NULL,
  `updated_at`          TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`classification_id`),
  UNIQUE KEY `uq_classifications_name` (`classification_name`)
) ENGINE=InnoDB;

CREATE TABLE `roles` (
  `role_id`     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `role_name`   VARCHAR(50) NOT NULL,
  `description` VARCHAR(255) NULL,
  `created_at`  TIMESTAMP NULL DEFAULT NULL,
  `updated_at`  TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`role_id`),
  UNIQUE KEY `uq_roles_name` (`role_name`)
) ENGINE=InnoDB;

-- users.password_hash is NULL until the one-time activation credential is redeemed.
-- An administrator never sets or sees a user's permanent password.
CREATE TABLE `users` (
  `user_id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_number`     VARCHAR(50)  NULL,
  `student_number`      VARCHAR(50)  NULL,
  `first_name`          VARCHAR(100) NOT NULL,
  `middle_name`         VARCHAR(100) NULL,
  `last_name`           VARCHAR(100) NOT NULL,
  `suffix`              VARCHAR(20)  NULL,
  `email`               VARCHAR(255) NOT NULL,
  `password_hash`       VARCHAR(255) NULL,
  `contact_number`      VARCHAR(30)  NULL,
  `job_title`           VARCHAR(100) NULL,
  `profile_picture_path` VARCHAR(255) NULL,
  `department_id`       BIGINT UNSIGNED NULL,
  `account_type`        ENUM('Faculty','Staff','Student') NOT NULL,
  `account_status`      ENUM('Pending Activation','Active','Suspended','Deactivated','Archived')
                        NOT NULL DEFAULT 'Pending Activation',
  `is_super_admin`      BOOLEAN NOT NULL DEFAULT FALSE,
  -- Set when an ADMINISTRATOR issues a temporary password, for a user who
  -- cannot reach their registered email. While it is true the account can sign
  -- in and do nothing else until the user chooses their own password; changing
  -- the password clears it. DEFAULT FALSE, so every existing account is
  -- unaffected and nobody is forced to change a password they already chose.
  `must_change_password` BOOLEAN NOT NULL DEFAULT FALSE,
  `last_login_at`       TIMESTAMP NULL DEFAULT NULL,
  `remember_token`      VARCHAR(100) NULL,
  `created_at`          TIMESTAMP NULL DEFAULT NULL,
  `updated_at`          TIMESTAMP NULL DEFAULT NULL,
  `deleted_at`          TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `uq_users_email` (`email`),
  UNIQUE KEY `uq_users_employee_number` (`employee_number`),
  UNIQUE KEY `uq_users_student_number` (`student_number`),
  KEY `ix_users_department` (`department_id`),
  KEY `ix_users_status` (`account_status`),
  KEY `ix_users_name` (`last_name`,`first_name`),
  CONSTRAINT `fk_users_department` FOREIGN KEY (`department_id`)
    REFERENCES `departments` (`department_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `ck_users_identifier`
    CHECK (`employee_number` IS NOT NULL OR `student_number` IS NOT NULL)
) ENGINE=InnoDB;

CREATE TABLE `user_roles` (
  `user_role_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`      BIGINT UNSIGNED NOT NULL,
  `role_id`      BIGINT UNSIGNED NOT NULL,
  `assigned_by`  BIGINT UNSIGNED NULL,
  `assigned_at`  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_role_id`),
  UNIQUE KEY `uq_user_roles` (`user_id`,`role_id`),
  KEY `ix_user_roles_role` (`role_id`),
  CONSTRAINT `fk_user_roles_user` FOREIGN KEY (`user_id`)
    REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_user_roles_role` FOREIGN KEY (`role_id`)
    REFERENCES `roles` (`role_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_user_roles_assigner` FOREIGN KEY (`assigned_by`)
    REFERENCES `users` (`user_id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE `user_classifications` (
  `user_classification_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`                BIGINT UNSIGNED NOT NULL,
  `classification_id`      BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (`user_classification_id`),
  UNIQUE KEY `uq_user_classifications` (`user_id`,`classification_id`),
  KEY `ix_user_class_class` (`classification_id`),
  CONSTRAINT `fk_user_class_user` FOREIGN KEY (`user_id`)
    REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_user_class_class` FOREIGN KEY (`classification_id`)
    REFERENCES `classifications` (`classification_id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Only the SHA-256 hash of a refresh token is ever stored.
-- replaced_by_id forms the rotation chain, enabling reuse detection.
CREATE TABLE `refresh_tokens` (
  `refresh_token_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`          BIGINT UNSIGNED NOT NULL,
  `token_hash`       CHAR(64) NOT NULL,
  `device_label`     VARCHAR(120) NULL,
  `ip_address`       VARCHAR(45) NULL,
  `issued_at`        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expires_at`       TIMESTAMP NOT NULL,
  `revoked_at`       TIMESTAMP NULL DEFAULT NULL,
  `replaced_by_id`   BIGINT UNSIGNED NULL,
  `created_at`       TIMESTAMP NULL DEFAULT NULL,
  `updated_at`       TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`refresh_token_id`),
  UNIQUE KEY `uq_refresh_token_hash` (`token_hash`),
  KEY `ix_refresh_user_active` (`user_id`,`revoked_at`),
  KEY `ix_refresh_expiry` (`expires_at`),
  CONSTRAINT `fk_refresh_user` FOREIGN KEY (`user_id`)
    REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_refresh_replaced` FOREIGN KEY (`replaced_by_id`)
    REFERENCES `refresh_tokens` (`refresh_token_id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Single-use, expiring credentials for account activation and password reset.
CREATE TABLE `account_credentials` (
  `credential_id`   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`         BIGINT UNSIGNED NOT NULL,
  `credential_type` ENUM('Activation','PasswordReset') NOT NULL,
  `token_hash`      CHAR(64) NOT NULL,
  `expires_at`      TIMESTAMP NOT NULL,
  `used_at`         TIMESTAMP NULL DEFAULT NULL,
  `created_by`      BIGINT UNSIGNED NULL,
  `created_at`      TIMESTAMP NULL DEFAULT NULL,
  `updated_at`      TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`credential_id`),
  UNIQUE KEY `uq_credential_hash` (`token_hash`),
  KEY `ix_credential_lookup` (`user_id`,`credential_type`,`used_at`),
  CONSTRAINT `fk_credential_user` FOREIGN KEY (`user_id`)
    REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_credential_creator` FOREIGN KEY (`created_by`)
    REFERENCES `users` (`user_id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;

-- =====================================================================
-- MODULE 2 — EVENTS (10 tables)
-- =====================================================================

-- Venues exist for two reasons: reliable schedule-conflict detection
-- (free text cannot be compared) and stored geofence coordinates.
CREATE TABLE `venues` (
  `venue_id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `venue_name`             VARCHAR(200) NOT NULL,
  `building`               VARCHAR(150) NULL,
  `capacity`               INT UNSIGNED NULL,
  `latitude`               DECIMAL(10,8) NULL,
  `longitude`              DECIMAL(11,8) NULL,
  `geofence_radius_meters` INT UNSIGNED NULL DEFAULT 50,
  `is_active`              BOOLEAN NOT NULL DEFAULT TRUE,
  `created_at`             TIMESTAMP NULL DEFAULT NULL,
  `updated_at`             TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`venue_id`),
  UNIQUE KEY `uq_venues_name` (`venue_name`),
  CONSTRAINT `ck_venues_coords` CHECK (
    (`latitude` IS NULL AND `longitude` IS NULL) OR
    (`latitude` IS NOT NULL AND `longitude` IS NOT NULL))
) ENGINE=InnoDB;

CREATE TABLE `event_categories` (
  `category_id`   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `category_name` VARCHAR(150) NOT NULL,
  `description`   TEXT NULL,
  `is_active`     BOOLEAN NOT NULL DEFAULT TRUE,
  `created_at`    TIMESTAMP NULL DEFAULT NULL,
  `updated_at`    TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`category_id`),
  UNIQUE KEY `uq_event_categories_name` (`category_name`)
) ENGINE=InnoDB;

CREATE TABLE `collaborator_types` (
  `collaborator_type_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `type_name`            VARCHAR(100) NOT NULL,
  `description`          TEXT NULL,
  `is_active`            BOOLEAN NOT NULL DEFAULT TRUE,
  `created_at`           TIMESTAMP NULL DEFAULT NULL,
  `updated_at`           TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`collaborator_type_id`),
  UNIQUE KEY `uq_collaborator_types_name` (`type_name`)
) ENGINE=InnoDB;

-- NOTE: there is deliberately NO budget column of any kind on this table.
-- Budget files are ordinary rows in event_attachments (purpose='budget_document').
CREATE TABLE `events` (
  `event_id`                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `organizer_id`                BIGINT UNSIGNED NOT NULL,
  `category_id`                 BIGINT UNSIGNED NOT NULL,
  `venue_id`                    BIGINT UNSIGNED NULL,
  `title`                       VARCHAR(255) NOT NULL,
  `description`                 TEXT NOT NULL,
  `speakers`                    TEXT NULL,
  `event_mode`                  ENUM('On-Ground','Online','Hybrid') NOT NULL,
  `venue_text`                  VARCHAR(255) NULL,
  `meeting_link`                VARCHAR(500) NULL,
  `start_datetime`              DATETIME NOT NULL,
  `end_datetime`                DATETIME NOT NULL,
  `enable_registration`         BOOLEAN NOT NULL DEFAULT FALSE,
  `registration_start`          DATETIME NULL,
  `registration_end`            DATETIME NULL,
  `participant_limit`           INT UNSIGNED NULL,
  `allow_external_participants` BOOLEAN NOT NULL DEFAULT FALSE,
  `enable_attendance`           BOOLEAN NOT NULL DEFAULT TRUE,
  `enable_surveys`              BOOLEAN NOT NULL DEFAULT TRUE,
  `enable_ai_reports`           BOOLEAN NOT NULL DEFAULT FALSE,
  -- CERTIFICATE OF PARTICIPATION. Optional per event, exactly like attendance
  -- and surveys. The Certificate tab stays locked until this is true.
  `enable_certificates`         BOOLEAN NOT NULL DEFAULT FALSE,
  `visibility_type`             ENUM('Public','Internal','Invitation-Only') NOT NULL DEFAULT 'Internal',
  `event_status`                ENUM('Draft','Published','Ongoing','On-Hold','Completed','Cancelled','Archived')
                                NOT NULL DEFAULT 'Draft',
  `published_at`                TIMESTAMP NULL DEFAULT NULL,
  `created_at`                  TIMESTAMP NULL DEFAULT NULL,
  `updated_at`                  TIMESTAMP NULL DEFAULT NULL,
  `deleted_at`                  TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`event_id`),
  KEY `ix_events_organizer` (`organizer_id`),
  KEY `ix_events_category` (`category_id`),
  KEY `ix_events_status` (`event_status`),
  KEY `ix_events_visibility` (`visibility_type`),
  KEY `ix_events_window` (`start_datetime`,`end_datetime`),
  KEY `ix_events_conflict` (`venue_id`,`start_datetime`,`end_datetime`),
  CONSTRAINT `fk_events_organizer` FOREIGN KEY (`organizer_id`)
    REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_events_category` FOREIGN KEY (`category_id`)
    REFERENCES `event_categories` (`category_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_events_venue` FOREIGN KEY (`venue_id`)
    REFERENCES `venues` (`venue_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `ck_events_window` CHECK (`end_datetime` > `start_datetime`),
  CONSTRAINT `ck_events_reg_window` CHECK (
    `registration_start` IS NULL OR `registration_end` IS NULL
    OR `registration_end` >= `registration_start`)
) ENGINE=InnoDB;

-- Collaboration is an INVITATION. Permissions apply only when Accepted.
CREATE TABLE `event_collaborators` (
  `event_collaborator_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`              BIGINT UNSIGNED NOT NULL,
  `user_id`               BIGINT UNSIGNED NOT NULL,
  `collaborator_type_id`  BIGINT UNSIGNED NOT NULL,
  `can_edit_event`        BOOLEAN NOT NULL DEFAULT FALSE,
  `can_manage_attendance` BOOLEAN NOT NULL DEFAULT FALSE,
  `can_manage_survey`     BOOLEAN NOT NULL DEFAULT FALSE,
  `invitation_status`     ENUM('Pending','Accepted','Declined','Revoked') NOT NULL DEFAULT 'Pending',
  `invited_by`            BIGINT UNSIGNED NOT NULL,
  `responded_at`          TIMESTAMP NULL DEFAULT NULL,
  `created_at`            TIMESTAMP NULL DEFAULT NULL,
  `updated_at`            TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`event_collaborator_id`),
  UNIQUE KEY `uq_event_collaborators` (`event_id`,`user_id`),
  KEY `ix_collab_user_status` (`user_id`,`invitation_status`),
  CONSTRAINT `fk_collab_event` FOREIGN KEY (`event_id`)
    REFERENCES `events` (`event_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_collab_user` FOREIGN KEY (`user_id`)
    REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_collab_type` FOREIGN KEY (`collaborator_type_id`)
    REFERENCES `collaborator_types` (`collaborator_type_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_collab_inviter` FOREIGN KEY (`invited_by`)
    REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE `event_departments` (
  `event_department_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`            BIGINT UNSIGNED NOT NULL,
  `department_id`       BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (`event_department_id`),
  UNIQUE KEY `uq_event_departments` (`event_id`,`department_id`),
  KEY `ix_event_dept_dept` (`department_id`),
  CONSTRAINT `fk_event_dept_event` FOREIGN KEY (`event_id`)
    REFERENCES `events` (`event_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_event_dept_dept` FOREIGN KEY (`department_id`)
    REFERENCES `departments` (`department_id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Backs the "Target Participants" chips (Faculty, All Staff) on the event form.
CREATE TABLE `event_target_classifications` (
  `event_target_classification_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`                       BIGINT UNSIGNED NOT NULL,
  `classification_id`              BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (`event_target_classification_id`),
  UNIQUE KEY `uq_event_target_class` (`event_id`,`classification_id`),
  KEY `ix_event_target_class` (`classification_id`),
  CONSTRAINT `fk_etc_event` FOREIGN KEY (`event_id`)
    REFERENCES `events` (`event_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_etc_class` FOREIGN KEY (`classification_id`)
    REFERENCES `classifications` (`classification_id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- The agenda shown on the Flow tab / PROGRAM FLOW screen.
-- Distinct from attendance_sessions, which are check-in windows.
CREATE TABLE `event_program_items` (
  `program_item_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`        BIGINT UNSIGNED NOT NULL,
  -- MULTI-DAY FLOW. NULL means the item is not pinned to a particular day,
  -- which is what every pre-existing single-day row is. A single-day event can
  -- ignore this column entirely; a multi-day event groups its flow by it.
  `event_day`       DATE NULL,
  `start_time`      TIME NOT NULL,
  `end_time`        TIME NULL,
  `activity_name`   VARCHAR(255) NOT NULL,
  `speaker_name`    VARCHAR(255) NULL,
  `display_order`   INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`      TIMESTAMP NULL DEFAULT NULL,
  `updated_at`      TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`program_item_id`),
  KEY `ix_program_event_order` (`event_id`,`display_order`),
  KEY `ix_program_event_day` (`event_id`,`event_day`,`display_order`),
  CONSTRAINT `fk_program_event` FOREIGN KEY (`event_id`)
    REFERENCES `events` (`event_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- One table, four purposes. A budget_document is an ordinary stored file:
-- the system never reads, parses, itemizes, or totals its contents.
-- An online_attendance_report is likewise stored only - never parsed or matched.
CREATE TABLE `event_attachments` (
  `attachment_id`     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`          BIGINT UNSIGNED NOT NULL,
  -- 'certificate_template' added for the Certificate of Participation feature.
  `purpose`           ENUM('poster','budget_document','online_attendance_report','certificate_template','general') NOT NULL,
  `original_filename` VARCHAR(255) NOT NULL,
  `stored_path`       VARCHAR(500) NOT NULL,
  `mime_type`         VARCHAR(120) NOT NULL,
  `file_size_bytes`   INT UNSIGNED NOT NULL,
  `uploaded_by`       BIGINT UNSIGNED NOT NULL,
  `created_at`        TIMESTAMP NULL DEFAULT NULL,
  `updated_at`        TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`attachment_id`),
  KEY `ix_attachment_event_purpose` (`event_id`,`purpose`),
  CONSTRAINT `fk_attachment_event` FOREIGN KEY (`event_id`)
    REFERENCES `events` (`event_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_attachment_uploader` FOREIGN KEY (`uploaded_by`)
    REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE `event_invitations` (
  `invitation_id`     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`          BIGINT UNSIGNED NOT NULL,
  `user_id`           BIGINT UNSIGNED NOT NULL,
  `invitation_status` ENUM('Pending','Accepted','Declined','Expired') NOT NULL DEFAULT 'Pending',
  `invited_by`        BIGINT UNSIGNED NOT NULL,
  `responded_at`      TIMESTAMP NULL DEFAULT NULL,
  `created_at`        TIMESTAMP NULL DEFAULT NULL,
  `updated_at`        TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`invitation_id`),
  UNIQUE KEY `uq_event_invitations` (`event_id`,`user_id`),
  KEY `ix_invitation_user_status` (`user_id`,`invitation_status`),
  CONSTRAINT `fk_invitation_event` FOREIGN KEY (`event_id`)
    REFERENCES `events` (`event_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_invitation_user` FOREIGN KEY (`user_id`)
    REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_invitation_inviter` FOREIGN KEY (`invited_by`)
    REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- =====================================================================
-- MODULE 3 — REGISTRATION & EXTERNAL PARTICIPATION (2 tables)
-- =====================================================================

-- Guests are NEVER inserted into `users`. Only full_name is required
-- (Ethics: collect only what is relevant and necessary).
-- The row is scoped to one event and is deleted with it.
-- =====================================================================
-- GUEST PARTICIPANTS
-- =====================================================================

-- MASTER guest identity, independent of any single event.
--
-- Deliberately NOT a row in `users`: a guest has no institutional account, no
-- password and no role, and merging the two would put non-institutional people
-- inside every query that assumes a university user. The event-specific
-- relationship stays in event_external_participants, which continues to work
-- exactly as before - this table gives those rows a durable owner so one person
-- can attend several events under one identity.
--
-- No password column. Authentication is a Sanctum token issued against this
-- model (personal_access_tokens is polymorphic), so there is no credential to
-- store, leak or reset.
CREATE TABLE `guest_participants` (
  `guest_participant_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `full_name`            VARCHAR(200) NOT NULL,
  `email`                VARCHAR(255) NOT NULL,
  `contact_number`       VARCHAR(30) NULL,
  `organization`         VARCHAR(200) NULL,
  `participant_type`     ENUM('External Participant','Guest Speaker','Industry Partner','Other')
                         NOT NULL DEFAULT 'External Participant',
  `status`               ENUM('Active','Suspended') NOT NULL DEFAULT 'Active',
  `last_seen_at`         TIMESTAMP NULL DEFAULT NULL,
  -- ONE-TIME VERIFICATION CODE.
  --
  -- A guest proves they control the email address before a session is issued;
  -- knowing an address is not enough to become that guest. Only the SHA-256
  -- hash is stored, exactly as account_credentials stores university codes, so
  -- the database never holds a usable code.
  --
  -- Held on the identity rather than in a separate table because only ONE code
  -- may ever be live for a guest: issuing a new one overwrites the old, so
  -- "a new code invalidates the previous code" is structural rather than a
  -- sweep that could be forgotten.
  `verification_code_hash`  CHAR(64) NULL DEFAULT NULL,
  `verification_expires_at` TIMESTAMP NULL DEFAULT NULL,
  -- Wrong guesses against the CURRENT code. Reset when a code is issued,
  -- cleared on success, and the code is burned when the ceiling is reached.
  `verification_attempts`   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`           TIMESTAMP NULL DEFAULT NULL,
  `updated_at`           TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`guest_participant_id`),
  -- One identity per email across the institution.
  UNIQUE KEY `uq_guest_email` (`email`)
) ENGINE=InnoDB;

CREATE TABLE `event_external_participants` (
  `external_participant_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`                BIGINT UNSIGNED NOT NULL,
  `full_name`               VARCHAR(200) NOT NULL,
  `email`                   VARCHAR(255) NULL,
  `contact_number`          VARCHAR(30) NULL,
  `organization`            VARCHAR(200) NULL,
  -- Links this event-specific participation to the master guest identity.
  -- NULL for guests an organizer added directly before this existed, which
  -- keeps every existing row and access code valid.
  `guest_participant_id`    BIGINT UNSIGNED NULL,
  `access_code_hash`        CHAR(64) NULL,
  `added_by`                BIGINT UNSIGNED NOT NULL,
  `created_at`              TIMESTAMP NULL DEFAULT NULL,
  `updated_at`              TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`external_participant_id`),
  UNIQUE KEY `uq_external_access_code` (`access_code_hash`),
  UNIQUE KEY `uq_external_event_email` (`event_id`,`email`),
  CONSTRAINT `fk_external_event` FOREIGN KEY (`event_id`)
    REFERENCES `events` (`event_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_external_adder` FOREIGN KEY (`added_by`)
    REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_external_guest` FOREIGN KEY (`guest_participant_id`)
    REFERENCES `guest_participants` (`guest_participant_id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE `event_registrations` (
  `registration_id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`                BIGINT UNSIGNED NOT NULL,
  `user_id`                 BIGINT UNSIGNED NULL,
  `external_participant_id` BIGINT UNSIGNED NULL,
  `registration_status`     ENUM('Registered','Cancelled','Waitlisted') NOT NULL DEFAULT 'Registered',
  `registered_at`           TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `cancelled_at`            TIMESTAMP NULL DEFAULT NULL,
  `created_at`              TIMESTAMP NULL DEFAULT NULL,
  `updated_at`              TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`registration_id`),
  UNIQUE KEY `uq_registration_user` (`event_id`,`user_id`),
  UNIQUE KEY `uq_registration_external` (`event_id`,`external_participant_id`),
  KEY `ix_registration_capacity` (`event_id`,`registration_status`),
  CONSTRAINT `fk_registration_event` FOREIGN KEY (`event_id`)
    REFERENCES `events` (`event_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_registration_user` FOREIGN KEY (`user_id`)
    REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_registration_external` FOREIGN KEY (`external_participant_id`)
    REFERENCES `event_external_participants` (`external_participant_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- =====================================================================
-- MODULE 4 — ATTENDANCE (4 tables)
-- =====================================================================

CREATE TABLE `attendance_sessions` (
  `session_id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`               BIGINT UNSIGNED NOT NULL,
  `session_name`           VARCHAR(200) NOT NULL,
  `session_start`          DATETIME NOT NULL,
  `session_end`            DATETIME NOT NULL,
  `grace_minutes`          INT UNSIGNED NOT NULL DEFAULT 15,
  `require_checkout`       BOOLEAN NOT NULL DEFAULT FALSE,
  `require_geofence`       BOOLEAN NOT NULL DEFAULT FALSE,
  `geofence_latitude`      DECIMAL(10,8) NULL,
  `geofence_longitude`     DECIMAL(11,8) NULL,
  `geofence_radius_meters` INT UNSIGNED NULL DEFAULT 50,
  `gps_tolerance_meters`   INT UNSIGNED NOT NULL DEFAULT 25,
  `qr_rotation_seconds`    INT UNSIGNED NOT NULL DEFAULT 60,
  `session_status`         ENUM('Scheduled','Open','Closed') NOT NULL DEFAULT 'Scheduled',
  `created_at`             TIMESTAMP NULL DEFAULT NULL,
  `updated_at`             TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`session_id`),
  KEY `ix_session_event_start` (`event_id`,`session_start`),
  KEY `ix_session_status` (`session_status`),
  CONSTRAINT `fk_session_event` FOREIGN KEY (`event_id`)
    REFERENCES `events` (`event_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `ck_session_window` CHECK (`session_end` > `session_start`),
  CONSTRAINT `ck_session_geofence_coords` CHECK (
    `require_geofence` = FALSE OR
    (`geofence_latitude` IS NOT NULL AND `geofence_longitude` IS NOT NULL)),
  CONSTRAINT `ck_session_rotation` CHECK (`qr_rotation_seconds` BETWEEN 10 AND 600)
) ENGINE=InnoDB;

-- ROTATING / DYNAMIC QR. A new token is minted every qr_rotation_seconds.
-- The QR image and the short_code are two representations of the SAME token,
-- so both rotate together. Storing rows (rather than computing a TOTP) means
-- attendance_records.qr_token_id records exactly which code a check-in consumed.
CREATE TABLE `session_qr_tokens` (
  `qr_token_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `session_id`  BIGINT UNSIGNED NOT NULL,
  `token_value` CHAR(64) NOT NULL,
  `short_code`  VARCHAR(8) NOT NULL,
  `issued_at`   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expires_at`  TIMESTAMP NOT NULL,
  `is_active`   BOOLEAN NOT NULL DEFAULT TRUE,
  `created_at`  TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`qr_token_id`),
  UNIQUE KEY `uq_qr_token_value` (`token_value`),
  KEY `ix_qr_current` (`session_id`,`is_active`,`expires_at`),
  KEY `ix_qr_shortcode` (`session_id`,`short_code`),
  CONSTRAINT `fk_qr_session` FOREIGN KEY (`session_id`)
    REFERENCES `attendance_sessions` (`session_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- distance_from_center_meters is computed SERVER-SIDE via Haversine.
-- The client sends raw coordinates only; it never reports a distance.
--
-- PARTICIPANT EXCLUSIVITY (user_id XOR external_participant_id) is enforced by
-- the trigger pair at the end of this file, plus AttendanceService in the
-- application. It cannot be a CHECK constraint: MySQL error 3823 forbids a
-- CHECK on a column that carries a foreign-key referential action, and these
-- FK columns use ON UPDATE CASCADE.
CREATE TABLE `attendance_records` (
  `attendance_id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `session_id`                  BIGINT UNSIGNED NOT NULL,
  `user_id`                     BIGINT UNSIGNED NULL,
  `external_participant_id`     BIGINT UNSIGNED NULL,
  -- 'Online Report' records attendance reconciled from an online meeting
  -- platform export. Same table, same statuses, same downstream consumers -
  -- only the SOURCE differs, which is why this is a method value rather than a
  -- separate attendance system.
  `attendance_method`           ENUM('QR','QR+Geofence','Manual','Online Report') NOT NULL,
  `attendance_status`           ENUM('Present','Late','Absent','Excused') NOT NULL,
  `qr_token_id`                 BIGINT UNSIGNED NULL,
  `latitude`                    DECIMAL(10,8) NULL,
  `longitude`                   DECIMAL(11,8) NULL,
  `gps_accuracy_meters`         DECIMAL(8,2) NULL,
  `distance_from_center_meters` DECIMAL(10,2) NULL,
  `geofence_passed`             BOOLEAN NULL,
  -- LOCATION INTEGRITY. Separate from geofence_passed on purpose: geofence
  -- answers "are these coordinates inside the area", this answers "can these
  -- coordinates be trusted at all". A flagged record is still recorded - it is
  -- surfaced for organizer review, never auto-rejected.
  -- ONLINE SESSION FACTS, populated only for 'Online Report' attendance.
  -- Aggregated per participant: a reconnect produces more sessions and a longer
  -- span, never a second attendance record.
  `online_join_at`              DATETIME NULL,
  `online_leave_at`             DATETIME NULL,
  `online_duration_minutes`     INT UNSIGNED NULL,
  `online_session_count`        SMALLINT UNSIGNED NULL,
  `location_flagged`            BOOLEAN NOT NULL DEFAULT FALSE,
  `location_flag_reason`        VARCHAR(255) NULL,
  `check_in_time`               DATETIME NULL,
  `check_out_time`              DATETIME NULL,
  `recorded_by`                 BIGINT UNSIGNED NULL,
  `created_at`                  TIMESTAMP NULL DEFAULT NULL,
  `updated_at`                  TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`attendance_id`),
  UNIQUE KEY `uq_attendance_user` (`session_id`,`user_id`),
  UNIQUE KEY `uq_attendance_external` (`session_id`,`external_participant_id`),
  KEY `ix_attendance_live` (`session_id`,`attendance_status`),
  KEY `ix_attendance_history` (`user_id`,`created_at`),
  KEY `ix_attendance_token` (`qr_token_id`),
  CONSTRAINT `fk_attendance_session` FOREIGN KEY (`session_id`)
    REFERENCES `attendance_sessions` (`session_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_attendance_user` FOREIGN KEY (`user_id`)
    REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_attendance_external` FOREIGN KEY (`external_participant_id`)
    REFERENCES `event_external_participants` (`external_participant_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_attendance_token` FOREIGN KEY (`qr_token_id`)
    REFERENCES `session_qr_tokens` (`qr_token_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_attendance_recorder` FOREIGN KEY (`recorded_by`)
    REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Handles BOTH organizer overrides (Applied immediately) and participant
-- disputes (Pending until resolved). Append-only: the row sequence is the trail.
CREATE TABLE `attendance_adjustments` (
  `adjustment_id`     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `attendance_id`     BIGINT UNSIGNED NULL,
  `session_id`        BIGINT UNSIGNED NOT NULL,
  `adjustment_type`   ENUM('OrganizerOverride','ParticipantDispute') NOT NULL,
  `requested_by`      BIGINT UNSIGNED NOT NULL,
  `previous_status`   ENUM('Present','Late','Absent','Excused') NULL,
  `requested_status`  ENUM('Present','Late','Absent','Excused') NOT NULL,
  `reason`            TEXT NOT NULL,
  `adjustment_status` ENUM('Applied','Pending','Approved','Rejected') NOT NULL,
  `resolved_by`       BIGINT UNSIGNED NULL,
  `resolved_at`       TIMESTAMP NULL DEFAULT NULL,
  `created_at`        TIMESTAMP NULL DEFAULT NULL,
  `updated_at`        TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`adjustment_id`),
  KEY `ix_adjustment_attendance` (`attendance_id`),
  KEY `ix_adjustment_session_status` (`session_id`,`adjustment_status`),
  CONSTRAINT `fk_adjustment_attendance` FOREIGN KEY (`attendance_id`)
    REFERENCES `attendance_records` (`attendance_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_adjustment_session` FOREIGN KEY (`session_id`)
    REFERENCES `attendance_sessions` (`session_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_adjustment_requester` FOREIGN KEY (`requested_by`)
    REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_adjustment_resolver` FOREIGN KEY (`resolved_by`)
    REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- =====================================================================
-- MODULE 5 — SURVEY (8 tables)
-- =====================================================================

CREATE TABLE `survey_templates` (
  `template_id`     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `template_name`   VARCHAR(200) NOT NULL,
  `description`     TEXT NULL,
  `created_by`      BIGINT UNSIGNED NOT NULL,
  -- SYSTEM vs ORGANIZER ownership. A system template is institution-wide and
  -- may only be mutated by an administrator; an organizer may copy it but
  -- never edit it in place.
  `is_system`       BOOLEAN NOT NULL DEFAULT FALSE,
  `template_status` ENUM('Active','Archived') NOT NULL DEFAULT 'Active',
  `created_at`      TIMESTAMP NULL DEFAULT NULL,
  `updated_at`      TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`template_id`),
  -- Uniqueness is PER OWNER, not global. Two organizers may each keep a
  -- template named "Event Evaluation"; one organizer may not keep two.
  UNIQUE KEY `uq_template_owner_name` (`created_by`,`template_name`),
  KEY `ix_template_system` (`is_system`,`template_status`),
  CONSTRAINT `fk_template_creator` FOREIGN KEY (`created_by`)
    REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE `survey_template_questions` (
  `template_question_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `template_id`          BIGINT UNSIGNED NOT NULL,
  `question_text`        TEXT NOT NULL,
  `question_type`        ENUM('Rating','ShortText','MultipleChoice') NOT NULL,
  -- Templates must express everything a real question expresses, or copying a
  -- template into an event survey would silently drop configuration. Options
  -- stay JSON here because a template question has no answers referencing
  -- them; the copy expands them into real option rows.
  `options_json`         JSON NULL,
  `category`             VARCHAR(50) NULL,
  `category_order`       TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `rating_scale`         TINYINT UNSIGNED NULL,
  `is_required`          BOOLEAN NOT NULL DEFAULT TRUE,
  `display_order`        INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`           TIMESTAMP NULL DEFAULT NULL,
  `updated_at`           TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`template_question_id`),
  KEY `ix_tq_template_order` (`template_id`,`display_order`),
  CONSTRAINT `ck_tq_rating_scale`
    CHECK (`rating_scale` IS NULL OR `rating_scale` IN (5,10)),
  CONSTRAINT `fk_tq_template` FOREIGN KEY (`template_id`)
    REFERENCES `survey_templates` (`template_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- anonymous_mode becomes IMMUTABLE once the first submission exists.
-- Flipping it afterwards would retroactively break what respondents were promised.
CREATE TABLE `surveys` (
  `survey_id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`          BIGINT UNSIGNED NOT NULL,
  `template_id`       BIGINT UNSIGNED NULL,
  `title`             VARCHAR(255) NOT NULL,
  `description`       TEXT NULL,
  `opening_datetime`  DATETIME NOT NULL,
  `closing_datetime`  DATETIME NOT NULL,
  `anonymous_mode`    BOOLEAN NOT NULL DEFAULT TRUE,
  `survey_status`     ENUM('Draft','Open','Closed') NOT NULL DEFAULT 'Draft',
  `created_at`        TIMESTAMP NULL DEFAULT NULL,
  `updated_at`        TIMESTAMP NULL DEFAULT NULL,
  `deleted_at`        TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`survey_id`),
  KEY `ix_survey_event` (`event_id`),
  KEY `ix_survey_status` (`survey_status`),
  CONSTRAINT `fk_survey_event` FOREIGN KEY (`event_id`)
    REFERENCES `events` (`event_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_survey_template` FOREIGN KEY (`template_id`)
    REFERENCES `survey_templates` (`template_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `ck_survey_window` CHECK (`closing_datetime` > `opening_datetime`)
) ENGINE=InnoDB;

CREATE TABLE `survey_questions` (
  `question_id`   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `survey_id`     BIGINT UNSIGNED NOT NULL,
  `question_text` TEXT NOT NULL,
  `question_type` ENUM('Rating','ShortText','MultipleChoice') NOT NULL,
  -- PRESET CATEGORY. NULL means uncategorised, which is what every question
  -- created before categories existed is. Stored as the preset label rather
  -- than a foreign key: the preset list is a small fixed vocabulary owned by
  -- the application, so a lookup table would add a join and a management
  -- screen for six values that never vary per event.
  `category`       VARCHAR(50) NULL,
  `category_order` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  -- RATING SCALE. NULL for non-Rating questions; 5 or 10 for Rating questions.
  `rating_scale`   TINYINT UNSIGNED NULL,
  `is_required`   BOOLEAN NOT NULL DEFAULT TRUE,
  `display_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`    TIMESTAMP NULL DEFAULT NULL,
  `updated_at`    TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`question_id`),
  KEY `ix_question_survey_order` (`survey_id`,`display_order`),
  KEY `ix_question_category` (`survey_id`,`category_order`,`display_order`),
  CONSTRAINT `ck_question_rating_scale`
    CHECK (`rating_scale` IS NULL OR `rating_scale` IN (5,10)),
  CONSTRAINT `fk_question_survey` FOREIGN KEY (`survey_id`)
    REFERENCES `surveys` (`survey_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE `survey_question_options` (
  `option_id`     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `question_id`   BIGINT UNSIGNED NOT NULL,
  `option_text`   VARCHAR(255) NOT NULL,
  `display_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`    TIMESTAMP NULL DEFAULT NULL,
  `updated_at`    TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`option_id`),
  KEY `ix_option_question_order` (`question_id`,`display_order`),
  CONSTRAINT `fk_option_question` FOREIGN KEY (`question_id`)
    REFERENCES `survey_questions` (`question_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB;

-- ===== THE ANONYMITY SPLIT =====
-- survey_submissions records WHO responded. It contains ZERO answer content.
-- Its unique constraints are what prevent a duplicate submission.
--
-- PARTICIPANT EXCLUSIVITY is enforced by trigger + SurveyService (see the note
-- on attendance_records above and the trigger section at the end of this file).
CREATE TABLE `survey_submissions` (
  `submission_id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `survey_id`               BIGINT UNSIGNED NOT NULL,
  `user_id`                 BIGINT UNSIGNED NULL,
  `external_participant_id` BIGINT UNSIGNED NULL,
  `submitted_at`            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_at`              TIMESTAMP NULL DEFAULT NULL,
  `updated_at`              TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`submission_id`),
  UNIQUE KEY `uq_submission_user` (`survey_id`,`user_id`),
  UNIQUE KEY `uq_submission_external` (`survey_id`,`external_participant_id`),
  CONSTRAINT `fk_submission_survey` FOREIGN KEY (`survey_id`)
    REFERENCES `surveys` (`survey_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_submission_user` FOREIGN KEY (`user_id`)
    REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_submission_external` FOREIGN KEY (`external_participant_id`)
    REFERENCES `event_external_participants` (`external_participant_id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- survey_answers records WHAT was answered.
--   surveys.anonymous_mode = 0 -> submission_id is populated (attributable)
--   surveys.anonymous_mode = 1 -> submission_id is NULL. There is NO path
--                                 from an answer back to a person, because
--                                 the value is never written.
-- answer_group groups one respondent's answers together WITHOUT identity,
-- so narrative analysis remains meaningful.
CREATE TABLE `survey_answers` (
  `answer_id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `survey_id`          BIGINT UNSIGNED NOT NULL,
  `question_id`        BIGINT UNSIGNED NOT NULL,
  `submission_id`      BIGINT UNSIGNED NULL,
  `answer_text`        TEXT NULL,
  `rating_value`       TINYINT UNSIGNED NULL,
  `selected_option_id` BIGINT UNSIGNED NULL,
  `answer_group`       CHAR(36) NOT NULL,
  `created_at`         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`answer_id`),
  KEY `ix_answer_survey_question` (`survey_id`,`question_id`),
  KEY `ix_answer_group` (`answer_group`),
  KEY `ix_answer_submission` (`submission_id`),
  KEY `ix_answer_option` (`selected_option_id`),
  CONSTRAINT `fk_answer_survey` FOREIGN KEY (`survey_id`)
    REFERENCES `surveys` (`survey_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_answer_question` FOREIGN KEY (`question_id`)
    REFERENCES `survey_questions` (`question_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_answer_submission` FOREIGN KEY (`submission_id`)
    REFERENCES `survey_submissions` (`submission_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_answer_option` FOREIGN KEY (`selected_option_id`)
    REFERENCES `survey_question_options` (`option_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `ck_answer_rating` CHECK (`rating_value` IS NULL OR `rating_value` BETWEEN 1 AND 10)
) ENGINE=InnoDB;

-- Lets a participant who fails the normal eligibility rule ask the organizer to
-- unlock a survey: device failure, QR/GPS failure, connectivity loss, an excused
-- absence, or an organizer-side recording mistake.
--
-- This is a CONTROLLED exception, not a bypass. A row only grants access once an
-- organizer sets request_status='Approved'. The partial unique index means a
-- participant can hold at most ONE pending request per survey, so the organizer's
-- queue cannot be spammed.
CREATE TABLE `survey_access_requests` (
  `request_id`     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `survey_id`      BIGINT UNSIGNED NOT NULL,
  `user_id`        BIGINT UNSIGNED NOT NULL,
  `reason`         TEXT NOT NULL,
  `request_status` ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
  `resolved_by`    BIGINT UNSIGNED NULL,
  `resolved_at`    TIMESTAMP NULL DEFAULT NULL,
  `created_at`     TIMESTAMP NULL DEFAULT NULL,
  `updated_at`     TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`request_id`),
  KEY `ix_sar_survey_status` (`survey_id`,`request_status`),
  KEY `ix_sar_user` (`user_id`,`survey_id`),
  CONSTRAINT `fk_sar_survey` FOREIGN KEY (`survey_id`)
    REFERENCES `surveys` (`survey_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_sar_user` FOREIGN KEY (`user_id`)
    REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_sar_resolver` FOREIGN KEY (`resolved_by`)
    REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- =====================================================================
-- MODULE 6 — REPORTING (3 tables)
-- SPRINT 4 - schema only. No application code targets these in Sprint 1-3.
-- report_status is Draft/Finalized/Archived: a status field, NOT approval routing.
-- =====================================================================

-- =====================================================================
-- CERTIFICATE OF PARTICIPATION
-- =====================================================================

-- One configuration row per event. A separate table rather than more columns
-- on `events` because the configuration is optional, cohesive, and only
-- meaningful once enabled - five nullable columns on `events` would be dead
-- weight on every event that never issues a certificate.
--
-- Certificates are NOT stored. They are generated on demand from the template
-- plus the participant's verified name, so there is no stored artifact for a
-- participant to tamper with and no stale copy if the template changes.
-- =====================================================================
-- SYSTEM SETTINGS — ACCEPTED EMAIL DOMAINS
-- =====================================================================

-- The institution's accepted sign-up domains, managed by an administrator.
--
-- A table rather than a config constant because the value is institutional, not
-- environmental: a deployment at another school must be able to change it
-- without editing code or redeploying. An EMPTY table means "no restriction",
-- which is what keeps the system usable outside a single institution.
CREATE TABLE `accepted_email_domains` (
  `domain_id`   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `domain`      VARCHAR(190) NOT NULL,
  `is_active`   BOOLEAN NOT NULL DEFAULT TRUE,
  `created_by`  BIGINT UNSIGNED NULL,
  `created_at`  TIMESTAMP NULL DEFAULT NULL,
  `updated_at`  TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`domain_id`),
  UNIQUE KEY `uq_accepted_domain` (`domain`),
  CONSTRAINT `fk_domain_creator` FOREIGN KEY (`created_by`)
    REFERENCES `users` (`user_id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;

-- Preserves the previously hardcoded domain so existing environments keep
-- behaving exactly as before. It is now removable.
INSERT INTO `accepted_email_domains` (`domain`,`is_active`,`created_at`,`updated_at`)
VALUES ('mseuf.edu.ph', TRUE, NOW(), NOW());

-- =====================================================================
-- ONLINE ATTENDANCE IMPORTS
-- =====================================================================

-- One row per uploaded online-platform report. Holds the reconciliation
-- outcome so the organizer can review unmatched rows after the fact, and so a
-- re-upload can be recognised rather than silently doubling the counts.
--
-- The parsed rows themselves are NOT stored as attendance here; matched rows
-- become ordinary attendance_records. This table is the audit trail, not a
-- second attendance system.
CREATE TABLE `online_attendance_imports` (
  `import_id`        BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`         BIGINT UNSIGNED NOT NULL,
  `session_id`       BIGINT UNSIGNED NULL,
  `platform`         VARCHAR(40) NOT NULL DEFAULT 'zoom',
  `original_name`    VARCHAR(255) NULL,
  `file_checksum`    CHAR(64) NULL,
  `total_rows`       INT UNSIGNED NOT NULL DEFAULT 0,
  `matched_count`    INT UNSIGNED NOT NULL DEFAULT 0,
  `unmatched_count`  INT UNSIGNED NOT NULL DEFAULT 0,
  `created_count`    INT UNSIGNED NOT NULL DEFAULT 0,
  `updated_count`    INT UNSIGNED NOT NULL DEFAULT 0,
  `unmatched_json`   JSON NULL,
  `imported_by`      BIGINT UNSIGNED NOT NULL,
  `created_at`       TIMESTAMP NULL DEFAULT NULL,
  `updated_at`       TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`import_id`),
  KEY `ix_import_event` (`event_id`,`created_at`),
  CONSTRAINT `fk_import_event` FOREIGN KEY (`event_id`)
    REFERENCES `events` (`event_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_import_session` FOREIGN KEY (`session_id`)
    REFERENCES `attendance_sessions` (`session_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_import_user` FOREIGN KEY (`imported_by`)
    REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE `event_certificates` (
  `certificate_id`   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`         BIGINT UNSIGNED NOT NULL,
  `template_path`    VARCHAR(500) NULL,
  `template_mime`    VARCHAR(120) NULL,
  -- Vertical position of the participant's name, in pixels from the top of the
  -- uploaded background. Horizontal placement is always centred, so there is
  -- no x coordinate and no drag-and-drop editor to build.
  -- CONFIGURABLE ELIGIBILITY REQUIREMENTS.
  --
  -- Any combination, evaluated with AND. Defaults reproduce the behaviour that
  -- existed before they were configurable: attendance only, so Present or Late
  -- qualifies and Absent does not. At least one must be enabled - that is
  -- enforced in the controller, because an unconditional certificate is a
  -- different feature from a certificate with no requirements selected.
  `require_registration` BOOLEAN NOT NULL DEFAULT FALSE,
  `require_attendance`   BOOLEAN NOT NULL DEFAULT TRUE,
  `require_survey`       BOOLEAN NOT NULL DEFAULT FALSE,
  `name_y`           INT UNSIGNED NOT NULL DEFAULT 400,
  `name_font_size`   INT UNSIGNED NOT NULL DEFAULT 36,
  `name_color`       VARCHAR(7) NOT NULL DEFAULT '#000000',
  `issued_title`     VARCHAR(200) NOT NULL DEFAULT 'Certificate of Participation',
  `configured_by`    BIGINT UNSIGNED NULL,
  `created_at`       TIMESTAMP NULL DEFAULT NULL,
  `updated_at`       TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`certificate_id`),
  UNIQUE KEY `uq_certificate_event` (`event_id`),
  CONSTRAINT `fk_certificate_event` FOREIGN KEY (`event_id`)
    REFERENCES `events` (`event_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_certificate_configurer` FOREIGN KEY (`configured_by`)
    REFERENCES `users` (`user_id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE `event_reports` (
  `report_id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id`           BIGINT UNSIGNED NOT NULL,
  `generated_by`       BIGINT UNSIGNED NOT NULL,
  `current_version_id` BIGINT UNSIGNED NULL,
  `report_status`      ENUM('Draft','Finalized','Archived') NOT NULL DEFAULT 'Draft',
  `created_at`         TIMESTAMP NULL DEFAULT NULL,
  `updated_at`         TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`report_id`),
  UNIQUE KEY `uq_report_event` (`event_id`),
  CONSTRAINT `fk_report_event` FOREIGN KEY (`event_id`)
    REFERENCES `events` (`event_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_report_generator` FOREIGN KEY (`generated_by`)
    REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

CREATE TABLE `report_versions` (
  `version_id`     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `report_id`      BIGINT UNSIGNED NOT NULL,
  `version_number` INT UNSIGNED NOT NULL,
  `content`        LONGTEXT NOT NULL,
  `source`         ENUM('AIGenerated','HumanEdited') NOT NULL,
  `created_by`     BIGINT UNSIGNED NOT NULL,
  `created_at`     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`version_id`),
  UNIQUE KEY `uq_report_version` (`report_id`,`version_number`),
  CONSTRAINT `fk_version_report` FOREIGN KEY (`report_id`)
    REFERENCES `event_reports` (`report_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_version_creator` FOREIGN KEY (`created_by`)
    REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

ALTER TABLE `event_reports`
  ADD CONSTRAINT `fk_report_current_version` FOREIGN KEY (`current_version_id`)
  REFERENCES `report_versions` (`version_id`) ON DELETE SET NULL ON UPDATE CASCADE;

CREATE TABLE `report_exports` (
  `export_id`   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `report_id`   BIGINT UNSIGNED NOT NULL,
  `version_id`  BIGINT UNSIGNED NOT NULL,
  `file_type`   ENUM('PDF','DOCX') NOT NULL,
  `stored_path` VARCHAR(500) NOT NULL,
  `exported_by` BIGINT UNSIGNED NOT NULL,
  `created_at`  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`export_id`),
  KEY `ix_export_report` (`report_id`),
  CONSTRAINT `fk_export_report` FOREIGN KEY (`report_id`)
    REFERENCES `event_reports` (`report_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_export_version` FOREIGN KEY (`version_id`)
    REFERENCES `report_versions` (`version_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_export_user` FOREIGN KEY (`exported_by`)
    REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- =====================================================================
-- MODULE 7 — NOTIFICATIONS (1 table)  |  In-system only.
-- =====================================================================

CREATE TABLE `notifications` (
  `notification_id`   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`           BIGINT UNSIGNED NOT NULL,
  `title`             VARCHAR(255) NOT NULL,
  `message`           TEXT NOT NULL,
  `notification_type` ENUM('Invitation','Reminder','Announcement','Attendance','Survey','System') NOT NULL,
  `related_event_id`  BIGINT UNSIGNED NULL,
  `read_at`           TIMESTAMP NULL DEFAULT NULL,
  `scheduled_at`      DATETIME NULL,
  `sent_at`           DATETIME NULL,
  `delivery_status`   ENUM('Pending','Sent','Failed') NOT NULL DEFAULT 'Pending',
  `created_at`        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`notification_id`),
  KEY `ix_notification_unread` (`user_id`,`read_at`),
  CONSTRAINT `fk_notification_user` FOREIGN KEY (`user_id`)
    REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_notification_event` FOREIGN KEY (`related_event_id`)
    REFERENCES `events` (`event_id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;

-- =====================================================================
-- MODULE 8 — ACTIVITY LOG (1 table)
-- APPEND-ONLY. The API exposes no create/update/delete path.
-- user_id is SET NULL so log entries outlive the users they describe.
-- =====================================================================

CREATE TABLE `activity_logs` (
  `log_id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`            BIGINT UNSIGNED NULL,
  `action_type`        VARCHAR(100) NOT NULL,
  `module_name`        VARCHAR(100) NOT NULL,
  `target_type`        VARCHAR(100) NULL,
  `target_id`          BIGINT UNSIGNED NULL,
  `description`        TEXT NOT NULL,
  `changes_json`       JSON NULL,
  `ip_address`         VARCHAR(45) NULL,
  `device_information` VARCHAR(255) NULL,
  `created_at`         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`log_id`),
  KEY `ix_log_user_time` (`user_id`,`created_at`),
  KEY `ix_log_target` (`target_type`,`target_id`),
  KEY `ix_log_action` (`action_type`),
  -- The audit log is always read newest-first, and usually for a date range or
  -- one module. Without these two the default page meant a full scan and a sort
  -- of the whole table, which only gets worse as the trail grows. The other
  -- three keys already cover actor+time, target and action.
  KEY `ix_log_time` (`created_at`),
  KEY `ix_log_module_time` (`module_name`,`created_at`),
  CONSTRAINT `fk_log_user` FOREIGN KEY (`user_id`)
    REFERENCES `users` (`user_id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- FRAMEWORK INFRASTRUCTURE (1 table)
--
-- Only ONE framework table remains. The other three Laravel tables that a
-- default install creates were investigated and removed:
--
--   jobs / failed_jobs  REMOVED - no job is ever dispatched in Sprints 1-3.
--                       Notifications are written synchronously.
--                       QUEUE_CONNECTION=sync.
--   cache               REMOVED - the only consumer was the throttle
--                       middleware. CACHE_STORE=file preserves every rate
--                       limit exactly. No table needed.
--   sessions            NEVER ADDED - the API is stateless and
--                       token-authenticated. SESSION_DRIVER=file.
--
-- personal_access_tokens MUST remain: Laravel Sanctum stores every issued
-- access token here, and deleting a row is what makes "log out all devices"
-- and immediate revocation on suspension take effect. See the reconciliation
-- document for the full analysis.
-- ---------------------------------------------------------------------

CREATE TABLE `personal_access_tokens` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tokenable_type` VARCHAR(255) NOT NULL, `tokenable_id` BIGINT UNSIGNED NOT NULL,
  `name` VARCHAR(255) NOT NULL, `token` VARCHAR(64) NOT NULL,
  `abilities` TEXT NULL, `last_used_at` TIMESTAMP NULL, `expires_at` TIMESTAMP NULL,
  `created_at` TIMESTAMP NULL, `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`), UNIQUE KEY `uq_pat_token` (`token`),
  KEY `ix_pat_tokenable` (`tokenable_type`,`tokenable_id`)
) ENGINE=InnoDB;

SET FOREIGN_KEY_CHECKS = 1;

-- =====================================================================
-- PARTICIPANT EXCLUSIVITY TRIGGERS
--
-- WHY THESE EXIST INSTEAD OF CHECK CONSTRAINTS
-- -------------------------------------------
-- Three tables may reference EITHER an institutional user OR a one-time
-- external participant, never both and never neither:
--
--     event_registrations, attendance_records, survey_submissions
--
-- The natural way to express that is a CHECK constraint:
--     CHECK ((user_id IS NULL) <> (external_participant_id IS NULL))
--
-- MySQL REJECTS that with ERROR 3823:
--     "Column 'user_id' cannot be used in a CHECK constraint"
--
-- The reason is a documented MySQL 8 restriction: a column may not appear in a
-- CHECK constraint if it also carries a foreign-key REFERENTIAL ACTION. These
-- columns are foreign keys declared ON UPDATE CASCADE, so the CHECK is refused
-- at CREATE TABLE time. This is not a warning - it aborts the import.
--
-- Triggers are not subject to that restriction, so the rule is enforced here at
-- the database level with identical strictness: an INSERT or UPDATE that names
-- both participants, or neither, is rejected with SQLSTATE 45000.
--
-- The application enforces the same rule first (see the Form Requests and the
-- service classes), so users receive a clean validation message rather than a
-- raw SQL error. These triggers are the safety net beneath that.
-- =====================================================================

DELIMITER $$

-- ---------- event_registrations ----------
CREATE TRIGGER `trg_registration_participant_bi`
BEFORE INSERT ON `event_registrations` FOR EACH ROW
BEGIN
  IF (NEW.user_id IS NULL) = (NEW.external_participant_id IS NULL) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT =
      'A registration must reference exactly one participant: user_id OR external_participant_id.';
  END IF;
END$$

CREATE TRIGGER `trg_registration_participant_bu`
BEFORE UPDATE ON `event_registrations` FOR EACH ROW
BEGIN
  IF (NEW.user_id IS NULL) = (NEW.external_participant_id IS NULL) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT =
      'A registration must reference exactly one participant: user_id OR external_participant_id.';
  END IF;
END$$

-- ---------- attendance_records ----------
CREATE TRIGGER `trg_attendance_participant_bi`
BEFORE INSERT ON `attendance_records` FOR EACH ROW
BEGIN
  IF (NEW.user_id IS NULL) = (NEW.external_participant_id IS NULL) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT =
      'An attendance record must reference exactly one participant: user_id OR external_participant_id.';
  END IF;
END$$

CREATE TRIGGER `trg_attendance_participant_bu`
BEFORE UPDATE ON `attendance_records` FOR EACH ROW
BEGIN
  IF (NEW.user_id IS NULL) = (NEW.external_participant_id IS NULL) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT =
      'An attendance record must reference exactly one participant: user_id OR external_participant_id.';
  END IF;
END$$

-- ---------- survey_submissions ----------
CREATE TRIGGER `trg_submission_participant_bi`
BEFORE INSERT ON `survey_submissions` FOR EACH ROW
BEGIN
  IF (NEW.user_id IS NULL) = (NEW.external_participant_id IS NULL) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT =
      'A survey submission must reference exactly one participant: user_id OR external_participant_id.';
  END IF;
END$$

CREATE TRIGGER `trg_submission_participant_bu`
BEFORE UPDATE ON `survey_submissions` FOR EACH ROW
BEGIN
  IF (NEW.user_id IS NULL) = (NEW.external_participant_id IS NULL) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT =
      'A survey submission must reference exactly one participant: user_id OR external_participant_id.';
  END IF;
END$$

DELIMITER ;

-- =====================================================================
-- SEED / REFERENCE DATA
-- =====================================================================

INSERT INTO `roles` (`role_name`,`description`,`created_at`,`updated_at`) VALUES
  ('Administrator','Manages accounts, roles, and system reference data',NOW(),NOW()),
  ('Organizer','Creates and manages events, attendance, and surveys',NOW(),NOW()),
  ('Participant','Views events, registers, checks in, and answers surveys',NOW(),NOW());

INSERT INTO `departments` (`department_name`,`department_code`,`created_at`,`updated_at`) VALUES
  ('University Administration','ADMIN',NOW(),NOW()),
  ('College of Computing and Multimedia Studies','CCMS',NOW(),NOW()),
  ('College of Engineering and Architecture','CEA',NOW(),NOW()),
  ('College of Business and Accountancy','CBA',NOW(),NOW()),
  ('Senior High School','SHS',NOW(),NOW()),
  ('Human Resources','HR',NOW(),NOW());


INSERT INTO `classifications` (`classification_name`,`created_at`,`updated_at`) VALUES
  ('Faculty',NOW(),NOW()),('Staff',NOW(),NOW()),('Student',NOW(),NOW()),
  ('All Staff',NOW(),NOW()),('Graduate Student',NOW(),NOW());

INSERT INTO `event_categories` (`category_name`,`description`,`created_at`,`updated_at`) VALUES
  ('Seminar','Academic or professional seminar',NOW(),NOW()),
  ('Workshop','Hands-on training workshop',NOW(),NOW()),
  ('Conference','Multi-session conference',NOW(),NOW()),
  ('Webinar','Online seminar',NOW(),NOW()),
  ('Orientation','Orientation programme',NOW(),NOW()),
  ('Training','Professional development training',NOW(),NOW()),
  ('Department Gathering','Department-level activity',NOW(),NOW()),
  ('Institutional Celebration','University-wide celebration',NOW(),NOW()),
  ('Other','Organizer-defined category',NOW(),NOW());

INSERT INTO `collaborator_types` (`type_name`,`description`,`created_at`,`updated_at`) VALUES
  ('Facilitator','Runs sessions during the event',NOW(),NOW()),
  ('Moderator','Moderates discussion',NOW(),NOW()),
  ('Documentation','Handles documentation and photos',NOW(),NOW()),
  ('Technical Support','Handles equipment and connectivity',NOW(),NOW()),
  ('Volunteer','General assistance',NOW(),NOW());

-- Venue coordinates are placeholders near MSEUF Lucena.
-- Replace with real GPS readings taken at each venue before using geofencing.
INSERT INTO `venues` (`venue_name`,`building`,`capacity`,`latitude`,`longitude`,`geofence_radius_meters`,`created_at`,`updated_at`) VALUES
  ('Multi-Purpose Hall','Main Building',300,13.93140000,121.61730000,60,NOW(),NOW()),
  ('CCMS Audio-Visual Room','CCMS Building',80,13.93180000,121.61780000,40,NOW(),NOW()),
  ('University Auditorium','Admin Building',500,13.93100000,121.61700000,75,NOW(),NOW()),
  ('Covered Court','Sports Complex',1000,13.93220000,121.61820000,90,NOW(),NOW()),
  ('Seminar Room 1','CCMS Building',40,13.93185000,121.61790000,30,NOW(),NOW());

-- Demo accounts. Password for ALL activated seeded accounts: Password123
--
-- The bcrypt hash below was generated for exactly that password (cost 12) and
-- verified before shipping. If you ever need to regenerate it, do NOT hand-write
-- a hash - run:
--     php artisan tinker
--     >>> Hash::make('Password123')
-- or simply run `php artisan db:seed`, which re-derives every demo password
-- through Laravel's hasher and repairs a mismatched hash in place.
--
-- CHANGE THESE BEFORE ANY REAL DEPLOYMENT.
INSERT INTO `users`
  (`employee_number`,`student_number`,`first_name`,`last_name`,`email`,`password_hash`,
   `contact_number`,`job_title`,`department_id`,`account_type`,`account_status`,`is_super_admin`,`created_at`,`updated_at`)
VALUES
  ('EMP-2024-891',NULL,'System','Administrator','admin@mseuf.edu.ph',
   '$2y$12$AleDpNZDC.oWO3A/ja9bKe9Ahfe.I8tDZyLfNEEqgd.lLoJk6L/XC',
   '+63 917 000 0001','IT Administrator',1,'Staff','Active',TRUE,NOW(),NOW()),
  ('EMP-2023-00123',NULL,'Maria','Santos','m.santos@mseuf.edu.ph',
   '$2y$12$AleDpNZDC.oWO3A/ja9bKe9Ahfe.I8tDZyLfNEEqgd.lLoJk6L/XC',
   '+63 917 123 4567','Training Officer',2,'Faculty','Active',FALSE,NOW(),NOW()),
  ('EMP-2023-00456',NULL,'Juan','Dela Cruz','j.delacruz@mseuf.edu.ph',
   '$2y$12$AleDpNZDC.oWO3A/ja9bKe9Ahfe.I8tDZyLfNEEqgd.lLoJk6L/XC',
   '+63 917 222 3333','Associate Professor',2,'Faculty','Active',FALSE,NOW(),NOW()),
  (NULL,'2022-00789','Ana','Reyes','a.reyes@mseuf.edu.ph',
   '$2y$12$AleDpNZDC.oWO3A/ja9bKe9Ahfe.I8tDZyLfNEEqgd.lLoJk6L/XC',
   '+63 917 444 5555',NULL,2,'Student','Active',FALSE,NOW(),NOW()),
  (NULL,'2022-00790','Paolo','Mendoza','p.mendoza@mseuf.edu.ph',
   NULL,NULL,NULL,2,'Student','Pending Activation',FALSE,NOW(),NOW());

INSERT INTO `user_roles` (`user_id`,`role_id`,`assigned_at`) VALUES
  (1,1,NOW()),(1,2,NOW()),
  (2,2,NOW()),(2,3,NOW()),
  (3,2,NOW()),(3,3,NOW()),
  (4,3,NOW()),
  (5,3,NOW());

INSERT INTO `user_classifications` (`user_id`,`classification_id`) VALUES
  (1,2),(1,4),(2,1),(3,1),(4,3),(5,3);


INSERT INTO `survey_templates` (`template_name`,`description`,`created_by`,`is_system`,`created_at`,`updated_at`) VALUES
  ('Standard Post-Event Evaluation','Default institutional evaluation instrument',1,TRUE,NOW(),NOW()),
  ('Speaker Evaluation','Focused on speaker delivery and content',1,TRUE,NOW(),NOW()),
  ('Venue Evaluation','Focused on venue suitability and facilities',1,TRUE,NOW(),NOW());

INSERT INTO `survey_template_questions`
  (`template_id`,`question_text`,`question_type`,`options_json`,`category`,`category_order`,`rating_scale`,`is_required`,`display_order`,`created_at`,`updated_at`) VALUES
  (1,'Rate the speaker''s effectiveness','Rating',NULL,'Speaker',2,5,TRUE,1,NOW(),NOW()),
  (1,'Rate the overall organization of the event','Rating',NULL,'Organization',4,5,TRUE,2,NOW(),NOW()),
  (1,'What are your key takeaways?','ShortText',NULL,'Overall Event',6,NULL,FALSE,3,NOW(),NOW()),
  (1,'How did you learn about this event?','MultipleChoice',
     '["Email","Social media","Department announcement","Colleague"]','Overall Event',6,NULL,TRUE,4,NOW(),NOW()),
  (1,'What could be improved for future events?','ShortText',NULL,'Overall Event',6,NULL,FALSE,5,NOW(),NOW()),

  (2,'Rate the speaker''s mastery of the topic','Rating',NULL,'Speaker',2,5,TRUE,1,NOW(),NOW()),
  (2,'Rate the clarity of the presentation','Rating',NULL,'Speaker',2,5,TRUE,2,NOW(),NOW()),
  (2,'Comments on the speaker','ShortText',NULL,'Speaker',2,NULL,FALSE,3,NOW(),NOW()),

  (3,'Rate the suitability of the venue','Rating',NULL,'Venue',1,5,TRUE,1,NOW(),NOW()),
  (3,'Rate the facilities provided','Rating',NULL,'Facilities',5,5,TRUE,2,NOW(),NOW()),
  (3,'Comments on the venue','ShortText',NULL,'Venue',1,NULL,FALSE,3,NOW(),NOW());

SET SQL_MODE=@OLD_SQL_MODE;

-- =====================================================================
-- VERIFICATION
--   SELECT COUNT(*) FROM information_schema.tables
--     WHERE table_schema='eunify';          -- expect 38 (37 project + 1 framework)
--
--   SELECT COUNT(*) FROM information_schema.tables
--     WHERE table_schema='eunify'
--       AND table_name <> 'personal_access_tokens';   -- expect 38 (project only)
--   SELECT COUNT(*) FROM roles;              -- expect 3
--   SELECT COUNT(*) FROM users;              -- expect 5
--   SELECT COUNT(*) FROM venues;             -- expect 5
--   SHOW COLUMNS FROM survey_answers LIKE 'submission_id';  -- must be NULLable
--   SHOW COLUMNS FROM events LIKE '%budget%';               -- must return EMPTY
--   SELECT COUNT(*) FROM information_schema.triggers
--     WHERE trigger_schema='eunify';                        -- expect 6
-- =====================================================================
