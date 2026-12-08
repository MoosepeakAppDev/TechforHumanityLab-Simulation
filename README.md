# Simulation Platform

This starter project provides a PHP/MySQL web application for a live emergency-management simulation platform.

## Features
- Secure login and role-based access
- Student, red team, and administrator roles
- Reports with editable drafts, version history, deadline/late markers, reviewer comments, and rubric scoring
- Public chat channels, threaded private messages, teacher broadcasts, news, map injects, and profiles
- Simulation state controls for not started, active, paused, and complete archive mode
- Teacher-controlled student engagement dashboard with optional class rank visibility
- Backup/restore tools, reusable scenario templates, and private instructor observer notes
- Sector dashboards, participant presence, media library, audit log, configurable rubrics, debrief dashboard, and student reflections
- Admin position catalog with add, rename, sector assignment, retirement/reassignment, and restore controls
- Role / sector calibration for aligning imported class roles with chat, report, broadcast, and dashboard sectors
- Instructor preflight checklist, deployment validation checklist, instructor runbook, and student quick-start guide
- Admin debrief exports for reports, report versions, rubric scores, review comments, broadcasts, chat, private messages, engagement points, engagement summaries, timeline, injects, deadlines, news schedule, and roster
- Admin reset tool for starting a fresh exercise after backups are exported
- Ready for deployment on Linux with Virtualmin + Apache + PHP + MySQL

## Suggested deployment stack
- Linux server
- Apache or Nginx
- PHP 8.x
- MySQL 8.x
- Virtualmin for hosting and domain management

## Database setup
Create the database and tables with the SQL below.

Existing installs are upgraded automatically when the app connects to MySQL. The database user needs `CREATE` and `ALTER` permission for the app to add new platform tables and columns as features are added.

```sql
CREATE DATABASE simulation_platform CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'sim_user'@'localhost' IDENTIFIED BY 'sim_password';
GRANT ALL PRIVILEGES ON simulation_platform.* TO 'sim_user'@'localhost';
FLUSH PRIVILEGES;

USE simulation_platform;

CREATE TABLE users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  full_name VARCHAR(255) NOT NULL,
  email VARCHAR(255) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role VARCHAR(50) NOT NULL,
  position VARCHAR(255) NOT NULL,
  force_password_change TINYINT(1) NOT NULL DEFAULT 0,
  last_seen_at DATETIME NULL,
  bio TEXT NULL,
  location VARCHAR(255) NULL,
  timezone VARCHAR(100) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE reports (
  id INT AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(255) NOT NULL,
  body TEXT NOT NULL,
  status VARCHAR(50) NOT NULL DEFAULT 'draft',
  user_id INT NULL,
  submitted_by_name VARCHAR(255) NULL,
  collaborated_roles TEXT NULL,
  submitter_role VARCHAR(100) NULL,
  submitter_position VARCHAR(255) NULL,
  submitter_sector VARCHAR(100) NULL,
  deadline_id INT NULL,
  deadline_label VARCHAR(255) NULL,
  report_day INT NULL,
  is_late TINYINT(1) NOT NULL DEFAULT 0,
  updated_at DATETIME NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE chat_messages (
  id INT AUTO_INCREMENT PRIMARY KEY,
  sender_name VARCHAR(255) NOT NULL,
  message TEXT NOT NULL,
  user_id INT NULL,
  channel VARCHAR(50) NOT NULL DEFAULT 'all',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE private_messages (
  id INT AUTO_INCREMENT PRIMARY KEY,
  sender_id INT NOT NULL,
  recipient_id INT NOT NULL,
  recipient_group VARCHAR(50) NULL,
  subject VARCHAR(255) NOT NULL,
  body TEXT NOT NULL,
  thread_id INT NULL,
  parent_id INT NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE point_events (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  event_type VARCHAR(50) NOT NULL,
  points INT NOT NULL DEFAULT 1,
  related_id INT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE report_versions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  report_id INT NOT NULL,
  version_number INT NOT NULL,
  title VARCHAR(255) NOT NULL,
  body TEXT NOT NULL,
  status VARCHAR(50) NOT NULL,
  collaborated_roles TEXT NULL,
  edited_by_user_id INT NULL,
  edited_by_name VARCHAR(255) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE report_rubric_scores (
  id INT AUTO_INCREMENT PRIMARY KEY,
  report_id INT NOT NULL,
  reviewer_id INT NOT NULL,
  reviewer_name VARCHAR(255) NOT NULL,
  accuracy INT NOT NULL,
  timeliness INT NOT NULL,
  collaboration INT NOT NULL,
  clarity INT NOT NULL,
  evidence_use INT NOT NULL,
  comments TEXT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE broadcast_messages (
  id INT AUTO_INCREMENT PRIMARY KEY,
  sender_id INT NOT NULL,
  sender_name VARCHAR(255) NOT NULL,
  audience VARCHAR(50) NOT NULL,
  subject VARCHAR(255) NOT NULL,
  body TEXT NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE submission_deadlines (
  id INT AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(255) NOT NULL,
  due_day INT NOT NULL DEFAULT 1,
  due_time TIME NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE scenario_templates (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(255) NOT NULL,
  description TEXT NULL,
  package_json LONGTEXT NOT NULL,
  created_by_user_id INT NULL,
  created_by_name VARCHAR(255) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE observer_notes (
  id INT AUTO_INCREMENT PRIMARY KEY,
  target_type VARCHAR(50) NOT NULL,
  target_id INT NULL,
  target_label VARCHAR(255) NULL,
  simulation_day INT NULL,
  note TEXT NOT NULL,
  created_by_user_id INT NULL,
  created_by_name VARCHAR(255) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE role_sector_overrides (
  position VARCHAR(255) PRIMARY KEY,
  sector_channel VARCHAR(50) NOT NULL,
  updated_by_user_id INT NULL,
  updated_by_name VARCHAR(255) NULL,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE news_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  headline VARCHAR(255) NOT NULL,
  body TEXT NOT NULL,
  release_day INT NOT NULL DEFAULT 1,
  source_date DATE NULL,
  image_path VARCHAR(255) NULL,
  media_id INT NULL,
  published_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE map_injects (
  id INT AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(255) NOT NULL,
  description TEXT NOT NULL,
  location VARCHAR(255) NOT NULL,
  latitude DECIMAL(10,7) NULL,
  longitude DECIMAL(10,7) NULL,
  image_path VARCHAR(255) NULL,
  release_day INT NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE report_feedback (
  id INT AUTO_INCREMENT PRIMARY KEY,
  report_id INT NOT NULL,
  reviewer_name VARCHAR(255) NOT NULL,
  feedback TEXT NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (report_id) REFERENCES reports(id) ON DELETE CASCADE
);

CREATE TABLE timeline_events (
  id INT AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(255) NOT NULL,
  description TEXT NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE simulation_settings (
  setting_key VARCHAR(100) PRIMARY KEY,
  setting_value VARCHAR(255) NOT NULL
);

INSERT INTO simulation_settings (setting_key, setting_value)
VALUES ('current_day', '1')
ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value);

INSERT INTO simulation_settings (setting_key, setting_value)
VALUES ('simulation_state', 'not_started')
ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value);

CREATE TABLE activity_events (
  id INT AUTO_INCREMENT PRIMARY KEY,
  event_type VARCHAR(50) NOT NULL,
  title VARCHAR(255) NOT NULL,
  body TEXT NULL,
  actor_name VARCHAR(255) NULL,
  actor_role VARCHAR(50) NULL,
  related_url VARCHAR(255) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE notifications (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  title VARCHAR(255) NOT NULL,
  body TEXT NULL,
  related_url VARCHAR(255) NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
```

## Create the first admin

Use `install.php` to create the first administrator with a strong unique password. Do not deploy a shared default administrator password.

The installer writes database credentials to `includes/installed_config.php` and creates `.installed`; both are excluded from version control. Keep those files private on the server. Demo data seeding is disabled by default and should only be enabled temporarily in a non-production environment with `ALLOW_DEMO_SEED`.

## Deployment on Linux / Virtualmin

For a Virtualmin-based deployment:

See [SETUP.md](SETUP.md) for a full step-by-step installation guide.
See [docs/virtualmin-subdirectory-install.md](docs/virtualmin-subdirectory-install.md) for subdirectory installation instructions.

1. Upload the project files to the site document root.
2. Ensure PHP 8.x and Apache are enabled.
3. Create the MySQL database and tables using the SQL above.
4. Point the domain to the project folder and verify that Apache can serve PHP files.
5. Use the sample config in the deploy folder as a starting point for your vhost.
6. Ensure the web server can write to `assets/uploads/map-injects` for incident image uploads.
7. Use the admin Simulation Control page to set the simulation state, download the news CSV template, import CSV articles, and advance the active simulation day.
8. Use Manage Map Injects to download the map inject CSV template, bulk import injects, assign release days, and remove injects during play.
9. Use Messages for private student-to-student, teacher/admin, and red-team group communication.
10. Use Role / Sector Calibration to verify imported roles map to the intended Local/City, State, Federal, Private Sector, or Red Team channels before running the exercise.
11. Serve the site over HTTPS, keep exported CSV backups outside the web root, and verify upload folders deny directory listing and PHP-like files.

## Next steps
- Add real authentication and registration
- Add report submission and review workflows
- Integrate a live map provider such as Leaflet + OpenStreetMap
- Add real-time chat and role-based permissions
- Expand the role list you provided into a configurable roster

## Daily reflections and After Action Report

During each active simulation day, students see one daily reflection prompt: “What did you accomplish today in your role within the simulation? What could you have done better?” A single response is saved per student and simulation day; students may update it that day. Earlier and future daily prompts are unavailable, including through a stale form or a direct link. Administrators can review daily entries from the gradebook and export them with their simulation day. Existing reflections are retained.

On Day 5, students also see the After Action Report (AAR), covering their work throughout the exercise, integration into their team, effectiveness in addressing issues, potential improvements, learning, and suggestions for future simulations. The AAR uses the report draft, submission, and review workflow. Incident reports remain available independently.

Existing default Day 1 report and Day 2 update deadlines are deactivated once on upgrade; the default final report deadline becomes After Action Report (AAR). Custom deadlines are retained. The database migration runs automatically on connection.

## Manage simulation positions

Administrators can open **Administration → Manage Positions** (also linked from the Admin Console and Manage Roles). Add a position with a sector, rename it, or change its sector. Renaming updates assigned users; existing report labels and collaborator history remain unchanged. Signed-in users receive updated assignments on their next request.

Retiring removes a position from new assignments, public registration, and collaboration choices. If users are assigned, choose another active position to move everyone to, or reassign people individually in Manage Roles first. Retired positions can be restored. To split a combined position, add both new positions, reassign participants, and retire the combined position.

The database catalog is seeded automatically once from the existing defaults and user assignments. Custom positions are included in debrief backups and scenario templates. Restoring a catalog merges names into the current catalog; positions with assigned users remain active. Older backups without a catalog continue to work, and roster restoration registers its assigned position names.

Validation: `php tests/positions.php` and `php tests/daily_reflections.php`. The regression harness uses SQLite with MySQL syntax translation; production runs on MySQL.

## Tests, migrations and local testing

- Run all automated tests: `php tests/run.php` (needs a local MySQL server; each suite uses its own throwaway database and web server, see `tests/lib/harness.php`).
- Schema changes are versioned, reversible migrations in `includes/migrations.php`. They apply automatically when the app connects. `php tools/migrate.php status` lists them and `php tools/migrate.php down [n]` rolls back the last `n` (and pauses automatic migration until `php tools/migrate.php up`).
- `php tests/dev_server.php` starts a throwaway, seeded copy of the site for manual testing.
- Sessions are stored in `storage/sessions/` (idle timeout `SESSION_IDLE_TIMEOUT`, default 8 hours). The web server user must be able to write there.
- Live updates use fast polling. One tab per browser asks `public/api/changes.php` every ~3 seconds whether anything changed, and pages fetch notifications or chat only when it has. The check reads small marker files in `storage/changes/` and never connects to MySQL (see `includes/changes.php`). That directory must also be writable by the web server. If it is not, pages fall back to the older 15-second (notifications) and 8-second (chat) polling. Override the location with `CHANGE_SIGNAL_PATH`.
- Collaborative report editing is behind a feature flag in Control Center > Feature Settings.
- See `docs/feedback-round-1.md` for the student-feedback changes and manual test steps.
