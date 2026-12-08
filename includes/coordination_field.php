<?php
// Shared "In-person coordination" fieldset for the report forms.
// Expects: $pdo, $user, $coordinationSelected (int[]), $coordinationNote (string)
$coordinationPeople = $pdo->prepare("SELECT id, full_name, position FROM users WHERE is_suspended = 0 AND role IN ('student', 'red_team') AND id <> ? ORDER BY full_name");
$coordinationPeople->execute([(int)$user['id']]);
?>
<fieldset class="coordination-fieldset">
  <legend>In-person coordination (optional)</legend>
  <p class="form-note">If you worked on this report face to face, record who with. They earn coordination credit when the report is submitted, and reviewers can see it.</p>
  <label for="coordination-users">People you coordinated with in person</label>
  <select id="coordination-users" name="coordination_user_ids[]" multiple size="5">
    <?php foreach ($coordinationPeople->fetchAll() as $person): ?>
      <option value="<?= (int)$person['id'] ?>" <?= in_array((int)$person['id'], $coordinationSelected, true) ? 'selected' : '' ?>><?= htmlspecialchars($person['full_name']) ?><?= !empty($person['position']) ? ' · ' . htmlspecialchars($person['position']) : '' ?></option>
    <?php endforeach; ?>
  </select>
  <p class="form-note">Hold Ctrl (Windows) or Command (Mac) to select more than one.</p>
  <label for="coordination-note">What you worked out together</label>
  <input id="coordination-note" type="text" name="coordination_note" maxlength="500" value="<?= htmlspecialchars($coordinationNote) ?>" placeholder="e.g. Agreed shelter staffing with EMS at the morning huddle">
</fieldset>
