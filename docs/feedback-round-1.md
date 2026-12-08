# Student feedback round 1: changes, decisions and test steps

Branch `feedback-round-1`, one commit per item on top of a baseline snapshot.
Every schema change is a reversible migration in `includes/migrations.php`
(`php tools/migrate.php status | up | down [n]`). No existing participant rows
are rewritten or deleted.

## Running the tests

```
php tests/run.php            # all suites (needs a local MySQL; see tests/lib/harness.php)
php tests/run.php points     # one suite
php tests/dev_server.php     # throwaway seeded site for manual testing (Ctrl+C stops it)
```

Each suite creates its own throwaway MySQL database and PHP web server and
drives the real pages over HTTP. Defaults: MySQL `root` with no password on
`localhost`; override with `SIM_TEST_DB_HOST`, `SIM_TEST_DB_USER`,
`SIM_TEST_DB_PASS`. The configured participant database is never opened.

`tests/dev_server.php` prints the URL and accounts (all passwords are
`password1234`): Ada Admin, Sam Student (Mayor), Eli Ems (EMS), Gia Governor,
Fay Federal, Rae Red (red team) and Dana Dual (two roles).

## Manual test steps

Use two browsers (or one normal and one private window) for anything that
involves two people.

### 1.1 Duplicate submissions
1. As Sam, open Submit Report, fill in a title and body, and double-click **Submit Report**. The buttons grey out; My Reports shows one report.
2. Press Back and submit the same form again. You land on My Reports with “already submitted, so no duplicate was created”.
3. As Sam, submit a report for the Bridge fire incident tagging EMS. As Eli, open Submit Report for the same incident and submit. Eli sees “This incident already has a report” with a link, and can only file a separate one after ticking “Submit as a separate report”.

### 1.2 Autosave
1. As Sam, start a report and type a paragraph. Below the form you see “Draft saved HH:MM” within about 2 seconds.
2. Log out, log back in, and open the same Submit Report link. The text is restored, with a “Discard draft” option.
3. Same for the daily reflection and for editing a report.
4. Signed-out case: start typing, then sign out in another tab and keep typing. A red banner explains you are signed out and the text is kept on this device. Sign in again in the other tab, return, and the status goes back to “Draft saved”.

### 1.3 Sessions and several tabs
1. Open Chat in two tabs and post from both. Both posts appear; neither tab shows “already submitted”.
2. Same with private messages from two tabs.
3. Leave a tab idle for over 30 minutes and then use it. You are still signed in (the idle limit is now 8 hours).

### 1.4 Login point
1. As Sam, sign in, out and in again several times. The dashboard engagement panel shows 1 login point for today.

### 1.5 Two roles
1. As Ada, open Manage Roles, pick a user and select an additional simulation role, e.g. give Rae Red the additional role “NY Senator”.
2. As Rae, Submit Report and My Reports are now in the menu. Reports file under NY Senator; red team chat still works.
3. As Dana (Police Chief + Fire Chief), Submit Report shows “Submitting as” with both roles.
4. Manage Roles warns about duplicate-name accounts and Student accounts holding Red Team positions.

### 1.6 Phantom incidents
1. Open the Live Map. Under the map, “N active incidents · X on the map · Y without a map location” adds up. “Not on the map” lists the Substation outage with the reason “Only one coordinate is recorded.”
2. As Ada, the list has an “Add location” link, and Manage Map Incidents flags the incident.

### 1.7 Performance
1. Open Chat and post from a second browser. The message appears within about 3 seconds without the page flickering or reloading.
2. In DevTools > Network, an idle page makes only a `changes.php` request every ~3 seconds (under 300 bytes). It used to download about 25 KB every 5 seconds. Polling stops while no tab of the browser is visible.
3. The Live Map shows all pins, with the incident cards below paginated 12 per page.

### 2 Notifications
1. As Sam, send Eli a direct message. Within about 3 seconds Eli sees a toast and a red badge on **Messages** in the header, on any page, including on a phone where the menu is collapsed.
2. Post “@Eli can you staff the shelter?” in chat. Eli gets a mention toast and the bell count goes up.
3. Post in Sam’s sector channel. Eli (same sector) sees the **Chat** badge go up; Fay (Federal) does not.
4. Tag EMS on a report. Eli gets “tagged you on a report”.
5. As Rae, return Sam’s report for revision in the Red Team Queue. Sam and Eli (the collaborator) get “returned for revision”.
6. Click the bell. The dropdown lists items with Mark read and Mark all read; Escape closes it and returns focus to the bell.
7. Open Notifications > Mute settings, mute “@mentions”, and repeat step 2. No toast, and the bell count is unchanged; the item is still listed. Mute direct messages and repeat step 1: the Messages badge still shows.

### Fast polling (follow-up to item 2)
1. As Eli, open the Dashboard in one tab and Chat > Local / City in a second tab. In DevTools > Network (either tab), only one of the tabs requests `changes.php`, about every 3 seconds. Neither tab requests `notifications.php` or `api/chat.php` while nothing happens, apart from a safety refresh once a minute.
2. As Sam, send Eli a direct message. Both of Eli's tabs show the Messages badge within about 3 seconds, and only one tab shows the toast.
3. As Sam, post in Local / City. Eli's open chat tab shows the post within about 3 seconds.
4. Close the tab that was making the `changes.php` requests. The other tab starts making them within a few seconds.
5. Leave Eli's tabs untouched for 5 minutes. Checks slow to every ~10 seconds (every ~30 seconds after 20 minutes). Moving the mouse brings them back to every ~3 seconds.

### 3 Finding people
1. Open the Personnel Directory. Each role shows its holder, presence (Active now / Present today / Not seen today), sector and a “Vacant role” flag. Try the search, the sector and presence filters, and “Show only filled roles”.
   Instructors are listed first in their own “Instructors” group with presence and a **Message** button (no Tag on report), and are not counted in the Roles / Filled / Vacant totals.
2. Click **Message** next to Eli to open a pre-addressed message, then **Tag on report** to tag them on one of your reports or start a new one pre-tagged.
3. A user without a photo sees “Add a profile photo” after signing in. **Not now** hides it; uploading a photo also removes it and the photo appears in the directory.

### 4 Reports, visibility, navigation
1. As Ada, edit the Bridge fire incident: set required roles (Mayor, EMS), a supporting article and a document link.
2. As Eli, open **My Incidents**. Bridge fire is under “Needs your role”, with article and document links.
3. Open the incident page. It shows required collaborators with holders and presence, the reports you can see, and the incident thread.
4. Click **Write a report for this incident** and scroll down. The incident summary and required roles stay visible beside the form; ticking EMS shows “✓ Tagged”.
5. As Eli (tagged on Sam’s report), **My Reports** shows it under “Tagged as collaborator” with its status.

### 5 Collaboration
1. On an incident page, post in **Incident thread**. Required-role holders get a notification, and new messages appear live for others.
2. As Ada, Control Center > Feature Settings, tick **Collaborative report editing (beta)**.
3. Sam and Eli (tagged) both open Edit on the same report. Each sees “… is also editing this report”. Eli saves first; when Sam saves, Sam is told Eli saved a newer version, keeps their text, and must click **Save anyway** to replace it. Sam gets “Eli edited your report”.

### 6 Scoring
1. As Sam, submit a report tagging EMS, and under “In-person coordination” select Gia with a note. After submitting, Eli has 1 collaborator credit, and Gia and Sam have 1 coordination credit each. Editing again adds nothing.
2. Open **How Points Work** (Simulation menu). The table lists every rule and the student’s own totals.

### 7 Small features
1. In the report editor, select text and click **B**, **I** or the list buttons (or press Ctrl/⌘+B). The submitted report shows bold, lists and headings.
2. Open **My saved notes** beside the editor, type, reload, and the notes are still there. **Insert notes into report** appends them to the report.
3. The collaborator picker defaults to “Show only filled roles (N of M)” and shows who holds each role; untick it to see all roles.

### 8 Red team submissions
1. As Rae (red team only), open Daily Reflection from the menu or the dashboard “Your Submissions” panel, write and save it. It autosaves while typing.
2. Set the day to 5. Rae opens **After Action Report (AAR)**: same questions plus two red-team questions, with no “Submitting as” or agency fields. Save a draft, then submit from My Reports.
3. As Ada, Debrief Export > “Export by participant group” > Reports > Red team only contains Rae’s AAR with participant_group “Red Team”. The Debrief Dashboard “Reflections and AARs by group” > Red team lists it.
4. Red team AARs are reviewed by instructors only. As Rae, try to accept your own AAR in the Red Team Queue: “You cannot review your own submission.” As another red team member, the AAR card shows “Red team AARs are reviewed by instructors only.” with no review form, and Detailed Review shows the same note. As Ada, bulk-assigning it to a red team reviewer is refused; Ada can accept it. Red team members still review students’ reports as before.
5. As Rae, open Submit Report (incident): refused. Open Edit on a student’s report: “Report not found.”
