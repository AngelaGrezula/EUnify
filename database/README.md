# EUnify Database — Import Guide

> For what the system actually does feature by feature, see
> `docs/07_FINAL_FEATURE_REFERENCE.md`.

**File:** `EUnify_Final_Database.sql`
**Engine:** MySQL 8.4 LTS (works on 8.0+) · InnoDB · utf8mb4

This one file creates the database, every key, constraint and index, and the
reference and demo data.

**On the table count:** the schema contains **39 physical tables** — the
**38 EUnify project tables** across eight modules, plus **one** Laravel
framework table, `personal_access_tokens` (Sanctum's access-token store).

Three other Laravel tables that a default install creates were investigated and
**removed**: `jobs` and `failed_jobs` (nothing dispatches a job in Sprints 1–3;
`QUEUE_CONNECTION=sync`) and `cache` (its only consumer was rate limiting, which
`CACHE_STORE=file` supports identically). No `sessions` table exists — the API is
stateless and token-authenticated.

The ERD, relational model and class diagram show the **38 project tables**.

---

## 1. Create the database

The SQL file creates it for you, so you can skip straight to the import.
If you would rather do it manually:

```sql
CREATE DATABASE eunify
  DEFAULT CHARACTER SET utf8mb4
  DEFAULT COLLATE utf8mb4_0900_ai_ci;
```

## 2. Import

### Option A — command line (recommended)

Open Command Prompt in the folder containing the SQL file:

```
mysql -u root -p < EUnify_Final_Database.sql
```

Enter your MySQL root password when prompted. **A successful import prints
nothing at all.** Silence means success.

If `mysql` is not recognised, use the full path:

```
"C:\Program Files\MySQL\MySQL Server 8.4\bin\mysql.exe" -u root -p < EUnify_Final_Database.sql
```

### Option B — MySQL Workbench

1. Open Workbench and connect to your local instance.
2. **Server → Data Import**
3. Choose **Import from Self-Contained File** and select `EUnify_Final_Database.sql`.
4. Leave *Default Target Schema* blank — the file creates `eunify` itself.
5. Click **Start Import**.
6. Success looks like: `Import Completed` with no red error rows.

---

## 3. Verify the import

Run these in Workbench or the `mysql` shell:

```sql
USE eunify;

-- Expect 39 (38 project tables + 1 Laravel framework table)
SELECT COUNT(*) AS table_count
FROM information_schema.tables WHERE table_schema = 'eunify';

-- Expect 38 (project tables only - this is what the ERD shows)
SELECT COUNT(*) AS project_table_count
FROM information_schema.tables
WHERE table_schema = 'eunify'
  AND table_name <> 'personal_access_tokens';

-- Expect 3
SELECT COUNT(*) FROM roles;

-- Expect 5
SELECT COUNT(*) FROM users;

-- Expect 5
SELECT COUNT(*) FROM venues;
```

### Confirm the triggers imported

```sql
SELECT trigger_name, event_manipulation, event_object_table
FROM information_schema.triggers WHERE trigger_schema='eunify';
-- Expect 6 rows: BEFORE INSERT and BEFORE UPDATE on
--   event_registrations, attendance_records, survey_submissions
```

These triggers enforce **participant exclusivity**: each of those three tables
must reference exactly one participant — an institutional `user_id` **or** an
`external_participant_id`, never both and never neither.

**Why a trigger and not a CHECK constraint?** MySQL rejects
`CHECK ((user_id IS NULL) <> (external_participant_id IS NULL))` with
**ERROR 3823: Column 'user_id' cannot be used in a CHECK constraint**, because
those columns are foreign keys carrying a referential action (`ON UPDATE
CASCADE`). MySQL 8 forbids a CHECK on any such column. Triggers are not subject
to that restriction, so the rule stays enforced in the database.

Prove it works:

```sql
-- Must FAIL with: "A registration must reference exactly one participant..."
INSERT INTO event_registrations (event_id,user_id,external_participant_id,registration_status,registered_at)
VALUES (1, 4, 1, 'Registered', NOW());
```

### Two checks that prove the design decisions are real

```sql
-- (1) ANONYMITY: submission_id MUST be nullable.
--     If it says NO under "Null", anonymous surveys cannot work.
SHOW COLUMNS FROM survey_answers LIKE 'submission_id';
-- Expect:  Field=submission_id | Null=YES

-- (2) NO BUDGET PROPOSAL: this must return an EMPTY result set.
--     Budget proposal creation is out of scope; budget files are ordinary
--     rows in event_attachments and the system reads nothing from them.
SHOW COLUMNS FROM events LIKE '%budget%';
-- Expect:  Empty set
```

---

## 4. Demo accounts

Every seeded account uses the password **`Password123`**.

| Email | Roles | Status |
|---|---|---|
| `admin@mseuf.edu.ph` | Administrator, Organizer | Active (super admin) |
| `m.santos@mseuf.edu.ph` | Organizer, Participant | Active |
| `j.delacruz@mseuf.edu.ph` | Organizer, Participant | Active |
| `a.reyes@mseuf.edu.ph` | Participant | Active |
| `p.mendoza@mseuf.edu.ph` | Participant | **Pending Activation** — deliberately, so you can demonstrate the activation flow |

> Change these before any real deployment. They exist for local development
> and for your sprint demonstrations.

---

## 5. Venue coordinates — read this before demonstrating geofencing

The seeded venue latitude/longitude values are **placeholders** near the MSEUF
Lucena campus. They are close enough to show the feature working, but they are
not surveyed positions.

Before you demonstrate geofence validation, stand at each venue, read your
phone's GPS coordinates, and update the rows:

```sql
UPDATE venues
   SET latitude = 13.93140000, longitude = 121.61730000, geofence_radius_meters = 60
 WHERE venue_name = 'Multi-Purpose Hall';
```

Attendance sessions inherit these coordinates automatically, so you only have
to do this once per venue.

---

## 6. Reset the database

To start over completely:

```sql
DROP DATABASE eunify;
```

Then re-import the SQL file. Every table, key and seed row is recreated.

---

## 7. Common import errors

| Error | Cause | Fix |
|---|---|---|
| `Access denied for user 'root'@'localhost'` | Wrong password | Re-enter it, or reset the MySQL root password |
| `Unknown collation: 'utf8mb4_0900_ai_ci'` | MySQL older than 8.0, or MariaDB | Install MySQL 8.0+. On MariaDB, replace that collation with `utf8mb4_unicode_ci` throughout the file |
| `ERROR 3823: Column 'user_id' cannot be used in a CHECK constraint` | An **older copy** of this SQL file | You have a superseded file. Use the current `EUnify_Final_Database.sql`, which uses triggers rather than CHECK constraints for participant exclusivity |
| `ERROR 1644 (45000)` on INSERT | Working as designed | Your INSERT named both participants or neither. Supply exactly one of `user_id` / `external_participant_id` |
| `Cannot add foreign key constraint` | The file was run partially or out of order | `DROP DATABASE eunify;` and import the whole file again from the start |
| `mysql is not recognized` | MySQL's `bin` folder is not on PATH | Use the full path shown in section 2, or add it to PATH |
| `Duplicate entry` on import | The database already exists with data | `DROP DATABASE eunify;` first |
