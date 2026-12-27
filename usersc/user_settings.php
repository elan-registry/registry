<?php
// This is a user-facing page
/*
UserSpice
An Open Source PHP User Management System
by the UserSpice Team at http://UserSpice.com

This program is free software: you can redistribute it and/or modify
it under the terms of the GNU General Public License as published by
the Free Software Foundation, either version 3 of the License, or
(at your option) any later version.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
GNU General Public License for more details.

You should have received a copy of the GNU General Public License
along with this program.  If not, see <http://www.gnu.org/licenses/>.
*/
require_once '../users/init.php';
// ELAN: start header
// Loads the elanregistry child theme, then the upstream prep.php.
require_once $abs_us_root . $us_url_root . 'usersc/includes/elanregistry_prep.php';

use ElanRegistry\Car\CarRepository;
use ElanRegistry\Car\CarVerificationManager;
use ElanRegistry\Exceptions\CarDatabaseException;
use ElanRegistry\Exceptions\OwnerDatabaseException;
use ElanRegistry\Exceptions\OwnerUpdateException;
use ElanRegistry\Exceptions\OwnerValidationException;
use ElanRegistry\Input as ElanInput;
use ElanRegistry\LogCategories;
use ElanRegistry\Owner;
// ELAN: end header

if (!securePage(Server::get('PHP_SELF'))) {
  die();
}

// Step-up authentication: re-verify the user's identity before account
// settings (email, password, etc.) can be viewed or changed. This is a no-op
// while inside the reauth grace window, so a user editing their settings is
// only prompted once per window — not on every save. A cloaked admin skips
// reauth (already authenticated to start the cloak) — same pattern as
// passkeys.php / totp_management.php; the cloak policy explicitly leaves
// password resets available to cloaked admins.
if (!isCloaked()) {
  forceReauth('', 'user_settings');
}

$hooks = getMyHooks();
includeHook($hooks, 'pre');

$emailQ = $db->query('SELECT * FROM email');
$emailR = $emailQ->first();
$pw_settings = $db->query("SELECT * FROM us_password_strength")->first();
if ($pw_settings->meter_active == 1) {
  $secondCol = "col-md-9";
} else {
  $secondCol = "col-md-12";
}

//PHP Goes Here!
$errors = [];
$successes = [];
$userId = $user->data()->id;
$grav = fetchProfilePicture($userId);
$validation = new Validate();
$userdetails = $user->data();

$allowPasswords = passwordsAllowed($settings->no_passwords);
// ELAN: start profile
$ownerId = (int) $userId;
$repo = new CarRepository(dbi());
$profileQ = $db->query('SELECT * FROM profiles WHERE user_id = ?', [$ownerId]);
if ($profileQ->count() === 0) {
  // usersc/scripts/during_user_creation.php adds the profile with each new
  // account. A missing row means that step failed.
  logger($ownerId, LogCategories::LOG_CATEGORY_USER, "user_settings.php: user {$ownerId} has no profiles row");
  echo '<h2>An error occurred loading your account. Please contact the registry.</h2>';
  exit;
}
$profiledetails = $profileQ->first();
// ELAN: end profile
//Temporary Success Message
$holdover = Input::get('success');
if ($holdover == 'true') {
  $successes[] = 'Account Updated';
}
if (!empty($_POST)) {
  $token = $_POST['csrf'];
  if (!Token::check($token)) {
    include $abs_us_root . $us_url_root . 'usersc/scripts/token_error.php';
  } else {
    includeHook($hooks, 'post');
    if (!empty($_POST['uncloak'])) {
      logger($user->data()->id, 'Cloaking', 'Attempting Uncloak');
      $res = endCloak();
      if ($res['ok']) {
        usSuccess("You are now you");
        Redirect::to($us_url_root . 'users/admin.php?view=users');
      } else {
        usError("Something went wrong. Please login again");
        Redirect::to($us_url_root . 'users/logout.php');
      }
    }
    // ELAN: start resume registry email
    // Owner self-service resume (#1895). It ends the request, so no other
    // field is written. The owner comes from the session, not from the POST.
    if (isset($_POST['resume_verification_emails'])) {
      $repo->beginTransaction();
      try {
        // The transaction covers the profile write and its audit row.
        $resumed = (new CarVerificationManager($repo))->clearSuppressedForOwnerByOwner($ownerId);
        // Read before the commit, so a failed read also changes nothing.
        $effectiveFlags = $repo->effectiveEmailFlags($ownerId);
        $repo->commit();
      } catch (CarDatabaseException $e) {
        $repo->rollback();
        logger($ownerId, LogCategories::LOG_CATEGORY_EMAIL_BOUNCED, "user_settings.php: OPT-OUT CLEARED BY OWNER failed for owner {$ownerId}: " . $e->getMessage());
        usError('Verification emails could not be resumed. Nothing was changed. Please try again or contact support.');
        Redirect::to('user_settings.php');
        exit;
      }

      // Resume clears only the owner's opt-out. A block or a bounce stays, so
      // the message must not say that emails start again.
      if ($effectiveFlags->blocked && !$resumed) {
        usError('Verification emails are paused because our email provider flagged your address. Change your email address or contact an admin.');
      } elseif ($effectiveFlags->blocked) {
        usWarning('Your opt-out is removed. Verification emails stay paused because our email provider flagged your address. Change your email address or contact an admin.');
      } elseif ($effectiveFlags->bounced && !$resumed) {
        usError('Verification emails are paused because email to your address bounced. Update your email address to turn them back on.');
      } elseif ($effectiveFlags->bounced) {
        usWarning('Your opt-out is removed. Verification emails stay paused because email to your address bounced. Update your email address to turn them back on.');
      } else {
        usSuccess('Registry email is resumed.');
      }
      Redirect::to('user_settings.php');
      exit;
    }
    // ELAN: end resume registry email
    //if you make it this far, we're going to mark your account as modified.  This will allow other plugins to work.  And it's not that serious.
    $db->update('users', $user->data()->id, ['modified' => date("Y-m-d")]);
    $displayname = Input::get('username');
    // ELAN: start no username change
    // The page has no username field. Without this, upstream reads the absent
    // field as a change to an empty name when username changes are on.
    $displayname = $userdetails->username;
    // ELAN: end no username change
    if ($userdetails->username != $displayname && ($settings->change_un == 1 || (($settings->change_un == 2) && ($user->data()->un_changed == 0)))) {
      $fields = [
        'username' => $displayname,
        'un_changed' => 1,
      ];
      $validation->check($_POST, [
        'username' => [
          'display' => lang('GEN_UNAME'),
          'required' => true,
          'unique_update' => 'users,' . $userId,
          'min' => $settings->min_un,
          'max' => $settings->max_un,
        ],
      ]);
      if ($validation->passed()) {
        if (($settings->change_un == 2) && ($user->data()->un_changed == 1)) {
          $msg = lang("REDIR_UN_ONCE");
          usError($msg);
          Redirect::to($us_url_root . 'users/user_settings.php');
        }
        $db->update('users', $userId, $fields);
        $successes[] = lang('GEN_UNAME') . ' ' . lang('GEN_UPDATED');
        logger($user->data()->id, 'User', "Changed username from $userdetails->username to $displayname.");
      } else {
        //validation did not pass
        foreach ($validation->errors() as $error) {
          $errors[] = $error;
        }
      }
    }
    // ELAN: start name length
    // Owner rejects a name over its limit. Reject a longer new name here,
    // before upstream writes it to users.
    $nameErrors = [];
    foreach (['fname' => 'GEN_FNAME', 'lname' => 'GEN_LNAME'] as $field => $label) {
      $name = ElanInput::raw($field);
      if ($name !== null && $name !== $userdetails->$field && mb_strlen($name) > Owner::NAME_MAX_LENGTH) {
        $nameErrors[] = lang($label) . ' must be ' . Owner::NAME_MAX_LENGTH . ' characters or less.';
        $_POST[$field] = $userdetails->$field;
      }
    }
    // ELAN: end name length
    //Update first name
    $fname = ucfirst(Input::get('fname'));
    if ($userdetails->fname != $fname) {
      $fields = ['fname' => $fname];
      $validation->check($_POST, [
        'fname' => [
          'display' => lang('GEN_FNAME'),
          'required' => true,
          'min' => 1,
          'max' => 60,
        ],
      ]);
      if ($validation->passed()) {
        $db->update('users', $userId, $fields);
        $successes[] = lang('GEN_FNAME') . ' ' . lang('GEN_UPDATED');
        logger($user->data()->id, 'User', "Changed fname from $userdetails->fname to $fname.");
      } else {
        //validation did not pass
        foreach ($validation->errors() as $error) {
          $errors[] = $error;
        }
      }
    }
    //Update last name
    $lname = ucfirst(Input::get('lname'));
    if ($userdetails->lname != $lname) {
      $fields = ['lname' => $lname];
      $validation->check($_POST, [
        'lname' => [
          'display' => lang('GEN_LNAME'),
          'required' => true,
          'min' => 1,
          'max' => 60,
        ],
      ]);
      if ($validation->passed()) {
        $db->update('users', $userId, $fields);
        $successes[] = lang('GEN_LNAME') . ' ' . lang('GEN_UPDATED');
        logger($user->data()->id, 'User', "Changed lname from $userdetails->lname to $lname.");
      } else {
        //validation did not pass
        foreach ($validation->errors() as $error) {
          $errors[] = $error;
        }
      }
    }
    if (!empty($_POST['password']) || $userdetails->email != $_POST['email']) {
      //Check password for email or pw update

      //Update email
      $email = Input::get('email');
      // ELAN: start raw email
      // Input::get() encodes ' and &. The confirmation email would go to the
      // encoded address, and an unchanged address would look like a change.
      $email = ElanInput::raw('email') ?? '';
      $emailStaged = false;
      // ELAN: end raw email
      if ($userdetails->email != $email && $settings->change_un != 3) {

        $fields = ['email' => $email];
        $validation->check($_POST, [
          'email' => [
            'display' => lang('GEN_EMAIL'),
            'required' => true,
            'valid_email' => true,
            'unique_update' => 'users,' . $userId,
            'min' => 5,
            'max' => 200,
          ],
        ]);
        if ($validation->passed()) {
          if ($emailR->email_act == 0 && $allowPasswords) {
            $db->update('users', $userId, $fields);
            $successes[] = lang('GEN_EMAIL') . ' ' . lang('GEN_UPDATED');
            logger($user->data()->id, 'User', "Changed email from $userdetails->email to $email.");
          }
          if ($emailR->email_act == 1 || !$allowPasswords) {
            $vericode = uniqid() . randomstring(15);
            $vericode_expiry = date('Y-m-d H:i:s', strtotime("+$settings->join_vericode_expiry hours", strtotime(date('Y-m-d H:i:s'))));
            $db->update('users', $userId, ['email_new' => $email, 'vericode' => hashVericode($vericode), 'vericode_expiry' => $vericode_expiry]);
            // ELAN: start email staged
            $emailStaged = true;
            // ELAN: end email staged
            //Send the email
            $options = [
              'fname' => $user->data()->fname,
              'email' => rawurlencode($user->data()->email),
              'vericode' => $vericode,
              'user_id' => $userId,
              'join_vericode_expiry' => $settings->join_vericode_expiry,
            ];
            $encoded_email = rawurlencode($email);
            $subject = lang('EML_VER');
            $body = email_body('_email_template_verify_new.php', $options);
            $email_sent = email($email, $subject, $body);
            if (!$email_sent) {
              $errors[] = lang('ERR_EMAIL');
            } else {
              $successes[] = lang('EML_CHK') . ' ' . $settings->join_vericode_expiry . ' ' . lang('T_HOURS');
            }
            if ($emailR->email_act == 1) {
              logger($user->data()->id, 'User', "Requested change email from $userdetails->email to $email. Verification email sent.");
            }
          }
        } else {
          //validation did not pass
          foreach ($validation->errors() as $error) {
            $errors[] = $error;
          }
        }
      }

      if ($allowPasswords && !empty($_POST['password'])) {
        $validation->check($_POST, [
          'password' => [
            'display' => lang('PW_NEW'),
            'required' => true,
            'min' => $settings->min_pw,
            'max' => $settings->max_pw,
          ],
          'confirm' => [
            'display' => lang('PW_CONF'),
            'required' => true,
            'matches' => 'password',
          ],
        ]);
        if ($pw_settings->meter_active == 1 && $pw_settings->enforce_rules == 1) {
          $doubleCheckPassword = userSpicePasswordStrength(Input::get('password'));
          if ($doubleCheckPassword['isValid'] == false) {
            //inject error before processing
            $validation->addError([lang("JOIN_INVALID_PW"), 'password']);
          }
        }
        foreach ($validation->errors() as $error) {
          $errors[] = $error;
        }
        // ELAN: start unreadable password
        // Input::get() returns '' for text that is not valid UTF-8 and for a
        // password of spaces only. The account would get the hash of ''.
        if (Input::get('password') === '') {
          $errors[] = lang('JOIN_INVALID_PW');
        }
        // ELAN: end unreadable password

        if (empty($errors)) {
          //process

          $new_password_hash = password_hash(Input::get('password'), PASSWORD_BCRYPT, ['cost' => 13]);
          // ELAN: start keep email link
          // Upstream always writes a new vericode here. That breaks the link
          // that this request just emailed (#2853). With no email change in this
          // request, the new code also cancels a change from an earlier request,
          // so a person who had access to the account cannot complete it.
          $user->update(['password' => $new_password_hash, 'force_pr' => 0]
            + ($emailStaged ? [] : ['vericode' => hashVericode(randomstring(15)), 'email_new' => null]), $user->data()->id);
          if (!$emailStaged && !empty($userdetails->email_new)) {
            usWarning('Your earlier email change is cancelled because you changed your password. To change your email address, enter the new address again.');
          }
          // ELAN: end keep email link
          $db->query("DELETE FROM users_session WHERE user_id = ?", [$user->data()->id]); // revoke remember-me tokens
          $successes[] = lang('PW_UPD');
          logger($user->data()->id, 'User', 'Updated password.');
          if ($settings->session_manager == 1) {
            $passwordResetKillSessions = passwordResetKillSessions();
            if (is_numeric($passwordResetKillSessions)) {
              if ($passwordResetKillSessions == 1) {
                $successes[] = lang('SESS_SUC') . ' 1 ' . lang('GEN_SESSION');
              }
              if ($passwordResetKillSessions > 1) {
                $successes[] = lang('SESS_SUC') . $passwordResetKillSessions . lang('GEN_SESSIONS');
              }
            } else {
              $errors[] = lang('ERR_FAIL_ACT') . $passwordResetKillSessions;
            }
          }
        }
      }
    }
    // ELAN: start owner contact
    // The upstream code above does not know the profile or the cars. This block
    // writes the owner contact fields through Owner, which also copies them to
    // the owner's cars. A website clear is a separate write.
    $ownerFields = [];
    $ownerSuccesses = [];
    // Added here, so that a long name does not stop a password change.
    $errors = array_merge($errors, $nameErrors);

    // Upstream stored the names HTML-encoded. Store the raw text. A direct email
    // change is raw already, but the cars need it. A staged email change writes
    // only email_new, so users.email is unchanged here and an unconfirmed
    // address never reaches a car.
    $storedUser = $db->query('SELECT fname, lname, email FROM users WHERE id = ?', [$ownerId])->first();
    if ($storedUser->fname != $userdetails->fname) {
      $ownerFields['fname'] = ucfirst(ElanInput::raw('fname') ?? '');
    }
    if ($storedUser->lname != $userdetails->lname) {
      $ownerFields['lname'] = ucfirst(ElanInput::raw('lname') ?? '');
    }
    if ($storedUser->email != $userdetails->email) {
      $ownerFields['email'] = ElanInput::raw('email') ?? '';
    }

    // The location picker can post an empty city and country, for example when
    // no result is selected. Keep the stored location then.
    $newCity = ElanInput::raw('city') ?? '';
    $newState = ElanInput::raw('state') ?? '';
    $newCountry = ElanInput::raw('country') ?? '';
    $locationChanged = $profiledetails->city != $newCity
      || $profiledetails->state != $newState
      || $profiledetails->country != $newCountry;
    if (($newCity !== '' || $newCountry !== '') && $locationChanged) {
      $validation->check($_POST, [
        'city' => ['display' => 'City', 'required' => true, 'min' => 1, 'max' => 100],
        'state' => ['display' => 'State', 'required' => true, 'min' => 1, 'max' => 100],
        'country' => ['display' => 'Country', 'required' => true, 'min' => 1, 'max' => 100],
      ]);
      if ($validation->passed()) {
        $ownerFields['city'] = ucfirst($newCity);
        $ownerFields['state'] = ucfirst($newState);
        $ownerFields['country'] = ucfirst($newCountry);
        $newLat = ElanInput::raw('lat') ?? '';
        $newLon = ElanInput::raw('lon') ?? '';
        if ($newLat !== '' && $newLon !== '') {
          $ownerFields['lat'] = $newLat;
          $ownerFields['lon'] = $newLon;
          $ownerSuccesses[] = 'Location updated successfully.';
        } else {
          $ownerSuccesses[] = 'Location text updated. Use the location picker to add coordinates for map display.';
        }
      } else {
        foreach ($validation->errors() as $error) {
          $errors[] = $error;
        }
      }
    }

    $clearWebsite = false;
    $newWebsite = ElanInput::raw('website');
    if ($newWebsite !== null && $profiledetails->website != $newWebsite) {
      // Remove the characters that are not legal in a URL.
      $websiteUrl = (string) preg_replace('/[^a-zA-Z0-9\-._~:\/?#\[\]@!$&\'()*+,;=%]/', '', $newWebsite);
      $websiteScheme = strtolower((string) parse_url($websiteUrl, PHP_URL_SCHEME));
      if ($newWebsite === '') {
        $clearWebsite = true;
      } elseif (strlen($websiteUrl) > 100) {
        // profiles.website and cars.website hold 100 characters.
        $errors[] = 'Website URL must be 100 characters or less.';
      } elseif (!filter_var($websiteUrl, FILTER_VALIDATE_URL)) {
        $errors[] = 'Website URL must start with http:// or https:// (e.g. https://example.com)';
        logger($ownerId, LogCategories::LOG_CATEGORY_VALIDATION_ERROR, "Invalid website URL rejected for user {$ownerId}");
      } elseif (!in_array($websiteScheme, ['http', 'https'], true)) {
        $errors[] = 'Website URL must use http:// or https:// (e.g. https://example.com)';
        logger($ownerId, LogCategories::LOG_CATEGORY_SECURITY, "Non-http/https website scheme rejected for user {$ownerId}: scheme='{$websiteScheme}'");
      } else {
        $ownerFields['website'] = $websiteUrl;
        $ownerSuccesses[] = 'Website updated.';
      }
    }

    // No "try again": after a failed car sync, a second submit finds no change
    // and copies nothing.
    $partialSaveMessage = 'Some of your changes may not be saved or copied to your cars. Check your details and contact support.';
    try {
      $syncResult = null;
      if ($ownerFields !== []) {
        $syncResult = (new Owner($ownerId))->updateProfileAndSync($ownerFields);
        $successes = array_merge($successes, $ownerSuccesses);
      }
      if ($clearWebsite) {
        // Owner::update() drops empty values, so it cannot clear the website.
        // This runs only after the write above succeeds. A failed write leaves
        // the website as it was. This sync covers all fields.
        if ($db->update('profiles', (int) $profiledetails->id, ['website' => ''])) {
          $successes[] = 'Website removed.';
          logger($ownerId, LogCategories::LOG_CATEGORY_USER, "Website removed by user {$ownerId}");
          $syncResult = (new Owner($ownerId))->syncOwnerFieldsToCars();
        } else {
          $errors[] = 'Failed to remove website. Please try again.';
          logger($ownerId, LogCategories::LOG_CATEGORY_DATABASE_ERROR, "Failed to clear website for user {$ownerId}: " . $db->errorString());
        }
      }

      if ($syncResult !== null && !$syncResult->isCompleteSuccess()) {
        // totalCount() includes the skipped cars, so name them too (#1954).
        $syncError = sprintf(
          'Owner details saved, but synchronized to only %d of %d car(s). %s',
          $syncResult->updatedCount(),
          $syncResult->totalCount(),
          $syncResult->failedCarsPhrase()
        );
        if ($syncResult->skippedCount() > 0) {
          $syncError .= ' ' . $syncResult->skippedCarsPhrase();
        }
        $errors[] = $syncError . ' Please contact support.';
      } elseif ($syncResult !== null && $syncResult->updatedCount() > 0) {
        $successes[] = "Owner details synchronized to {$syncResult->updatedCount()} car(s).";
      }
    } catch (OwnerValidationException | OwnerUpdateException $e) {
      // Owner wrote nothing. Upstream can have saved a name or an email already.
      logger($ownerId, $e->getLogCategory(), "user_settings.php: owner profile update failed for user {$ownerId}: " . $e->getMessage());
      $errors[] = array_intersect_key($ownerFields, ['fname' => 0, 'lname' => 0, 'email' => 0]) === []
        ? $e->getUserMessage()
        : $partialSaveMessage;
    } catch (OwnerDatabaseException | CarDatabaseException $e) {
      // The load or the car sync failed. The profile can be saved already, so
      // the message must not say that nothing was saved.
      logger($ownerId, LogCategories::LOG_CATEGORY_DATABASE_ERROR, "user_settings.php: owner load or car sync failed for user {$ownerId}: " . $e->getMessage());
      $errors[] = $partialSaveMessage;
    }
    // ELAN: end owner contact
  }

  sessionValMessages($errors, $successes);
  Redirect::to("user_settings.php");
}

// ELAN: start paused email notice
// An opt-out or a provider block pauses verification email for every car of the
// owner. Resume clears only the opt-out. A block applies while its stored
// address is the current users.email, or is empty (#2356).
$effectiveFlags = $repo->effectiveEmailFlags($ownerId);
$ownerClearable = $effectiveFlags->optedOut;
$emailBlocked = $effectiveFlags->blocked;
$emailSuppressed = $ownerClearable || $emailBlocked;
$pausedCarCount = $emailSuppressed ? count($repo->findVerificationStateByOwner($ownerId)) : 0;
// ELAN: end paused email notice

?>
<div class="container my-5">
  <div class="row">
    <?php // ELAN: start no profile picture. Upstream has a Gravatar picture here and a notice below the heading. The registry shows no profile pictures. ?>
    <main class="col-12">
    <?php // ELAN: end no profile picture ?>
      <h1><?= lang('SET_UPDATE'); ?></h1>
      <?php
      // ELAN: start no profile picture notice. Upstream shows the SET_GRAVITAR notice here.
      // ELAN: end no profile picture notice
      if ($errors) {
        display_errors($errors);
      }
      if ($successes) {
        display_successes($successes);
      }
      includeHook($hooks, 'body');
      if (isCloaked()) { ?>
        <p>
        <form action="" method="post">
          <?= tokenHere(); ?>
          <input type="hidden" name="uncloak" value="Uncloak!">
          <button class="btn btn-danger" type="submit">Uncloak</button>
        </form>
        </p>
      <?php } // End cloak button 
      ?>
      <?php // ELAN: start resume section ?>
      <?php if ($emailSuppressed): ?>
        <section id="resume-emails" class="mb-4">
          <p>
            <?php // A block alone does not stop a message from an admin, so the text says that all registry email is paused only for an opt-out. ?>
            <?= $ownerClearable ? 'Registry email is paused for you.' : 'Some registry email is paused for you.' ?> This includes verification email for <?= $pausedCarCount ?> of your cars.
          </p>
          <?php if ($ownerClearable): ?>
            <p>You opted out. The opt-out stops all registry email except account mail (password reset, sign-in, and email change). Resume to get registry email again.</p>
            <form name="resumeVerificationEmails" action="" method="post">
              <input type="hidden" name="csrf" value="<?= htmlspecialchars(Token::generate(), ENT_QUOTES, 'UTF-8') ?>" />
              <button class="btn btn-primary" type="submit" name="resume_verification_emails" value="1">Resume registry email</button>
            </form>
          <?php endif; ?>
          <?php if ($emailBlocked): ?>
            <p class="mt-2 mb-0">Our email provider flagged your address.<?= $ownerClearable ? ' This button does not clear that flag.' : '' ?> The flag stops verification email and messages from other owners. Change your email address or <a href="<?= htmlspecialchars($us_url_root . 'app/owner/contact/index.php', ENT_QUOTES, 'UTF-8') ?>">contact an admin</a>.</p>
          <?php endif; ?>
        </section>
      <?php endif; ?>
      <?php // ELAN: end resume section ?>
      <div class="border bg-body-tertiary p-4 alternate-background">
        <form name="updateAccount" action="" method="post">
          <!-- Username -->
          <?php
          $readonly_username = ($settings->change_un == 0 || $settings->change_un == 3 || ($settings->change_un == 2 && $userdetails->un_changed == 1));
          $input_class = $readonly_username ? "form-control-plaintext" : "form-control";
          $readonly_email = ($settings->change_un == 3);
          $email_input_class = $readonly_email ? "form-control-plaintext" : "form-control";
          ?>
          <?php // ELAN: start no username field. Upstream has the username row here. ?>
          <?php // ELAN: end no username field ?>
          <!-- First Name -->
          <div class="row mb-3" id="fname-group">
            <label for="fname" class="col-form-label col-12 col-md-3text-end"><?= lang('GEN_FNAME'); ?></label>
            <div class="col-12 <?= $secondCol ?>">
              <input class="form-control" type="text" id="fname" name="fname" value="<?= safeReturn($userdetails->fname, true); ?>" autocomplete="off" />
            </div>
          </div>
          <div class="row mb-3" id="lname-group">
            <label for="lname" class="col-form-label col-12 col-md-3text-end"><?= lang('GEN_LNAME'); ?></label>
            <div class="col-12 <?= $secondCol ?>">
              <input class="form-control" type="text" id="lname" name="lname" value="<?= safeReturn($userdetails->lname, true); ?>" autocomplete="off" />
            </div>
          </div>

          <?php // ELAN: start location and website ?>
          <div class="row mb-3" id="location-group">
            <div class="col-12 <?= $secondCol ?>">
            <span class="col-form-label d-block">Location</span>
            <p class="text-body-secondary small">
              <i class="fas fa-info-circle" aria-hidden="true"></i>
              Use GPS button on mobile or search for your location. Your location will be synchronized to all your registered cars.
            </p>
            <div id="location-picker-settings" class="location-picker-container"></div>
            </div>
          </div>
          <div class="row mb-3" id="website-group">
            <label for="website" class="col-form-label col-12">Website</label>
            <div class="col-12 <?= $secondCol ?>">
              <input class="form-control" type="text" id="website" name="website" maxlength="100" value="<?= htmlspecialchars($profiledetails->website ?? '', ENT_QUOTES, 'UTF-8') ?>" aria-describedby="website-help" />
              <div class="form-text" id="website-help">Anyone can see this on the public page of each car you own.</div>
            </div>
          </div>
          <?php // The email notices link to this anchor. ?>
          <div id="account-email"></div>
          <?php // ELAN: end location and website ?>
          <!-- Email -->
          <div class="row mb-3" id="email-group">
            <label for="email" class="col-form-label col-12 col-md-3text-end"><?= lang('GEN_EMAIL'); ?></label>
            <div class="col-12 <?= $secondCol ?>">
              <input class="<?= $email_input_class; ?>" type="email" id="email" name="email" value="<?= safeReturn($userdetails->email, true); ?>" autocomplete="off" <?= $readonly_email ? 'readonly' : ''; ?> />
              <?php if ($readonly_email) { ?>
                <sup>
                  <span class="input-group-addon" data-toggle="tooltip" title="<?= lang('SET_NOCHANGE_EMAIL'); ?>"><?= lang('SET_WHY'); ?></span>
                </sup>
              <?php } ?>
            </div>
          </div>


          <?php if ($allowPasswords) { ?>
            <div class="row mb-3" id="password-group">
              <label for="password" class="col-form-label col-12 col-md-3text-end"><?= lang('PW_NEW'); ?></label>
              <div class="col-12 <?= $secondCol ?>">
                <div class="input-group">
                  <?php // ELAN: start show password button. Upstream has the button before the input. ?>
                  <input class="form-control" type="password" name="password" id="password" <?= ($pw_settings->meter_active == 1) ? 'aria-describedby="passwordhelp"' : '' ?> autocomplete="off">
                  <button type="button" class="btn btn-secondary input-group-addon password_view_control" aria-label="<?= lang('PW_SHOWS'); ?>" aria-controls="password confirm"><span class="fa fa-eye" aria-hidden="true"></span></button>
                  <?php // ELAN: end show password button ?>
                </div>

                <label for="confirm" class="col-form-label col-12 col-md-3text-end"><?= lang('PW_CONF'); ?></label>

                <div class="input-group">
                  <?php // ELAN: start show confirm button. Upstream has the button before the input. ?>
                  <input type="password" id="confirm" name="confirm" class="form-control" autocomplete="new-password" aria-describedby="confirm-help">
                  <button type="button" class="btn btn-secondary input-group-addon password_view_control" aria-label="<?= lang('PW_SHOWS'); ?>" aria-controls="password confirm"><span class="fa fa-eye" aria-hidden="true"></span></button>
                  <?php // ELAN: end show confirm button ?>
                  <span id="confirm-help" class="visually-hidden"><?= lang('SET_PW_MATCH'); ?></span>
                  <span class="btn btn-secondary input-group-addon" data-toggle="tooltip" title="<?= lang('SET_PW_MATCH'); ?>" aria-hidden="true">?</span>
                </div>
              </div>
              <?php if ($pw_settings->meter_active == 1) { ?>
                <div class="col-md-3">
                  <?php
                  if (file_exists($abs_us_root . $us_url_root . 'usersc/includes/password_meter.php')) {
                    include($abs_us_root . $us_url_root . 'usersc/includes/password_meter.php');
                  } else {
                    include($abs_us_root . $us_url_root . 'users/includes/password_meter.php');
                  }
                  ?>
                </div>
              <?php } ?>
            </div>
          <?php } ?>
          <?php includeHook($hooks, 'form'); ?>
          <input type="hidden" name="csrf" value="<?= Token::generate(); ?>" />
          <div class="row my-4">
            <div class="col-6 text-end">
              <input class="btn btn-primary" type="submit" value="<?= lang('GEN_UPDATE'); ?>" />
            </div>
            <div class="col-6 text-start">
              <a class="btn btn-secondary" href="<?= $us_url_root ?>users/account.php"><?= lang('GEN_CANCEL'); ?></a>
            </div>
          </div>
        </form>
      </div> <!-- End of form "well" -->
      <?php
      if (isset($user->data()->oauth_provider) && $user->data()->oauth_provider != null) {
        echo lang('ERR_GOOG');
      }
      includeHook($hooks, 'bottom');
      ?>
    </main>
  </div>
</div>

<script nonce="<?=htmlspecialchars($userspice_nonce ?? '')?>">
  $(document).ready(function() {
    // $('body').removeClass('is-collapsed');
    // $('.meetingPag').DataTable({searching: false, paging: false, info: false});

    $('[data-toggle="popover"], .pwpopover').popover();
    $('.pwpopover').on('click', function(e) {
      $('.pwpopover').not(this).popover('hide');
    });
    $('.modal').on('hidden.bs.modal', function() {
      $('.pwpopover').popover('hide');
    });
  });
</script>
<script nonce="<?= htmlspecialchars($userspice_nonce ?? '') ?>" src="<?= $us_url_root ?>users/js/password-view.js?v=<?= filemtime($abs_us_root . $us_url_root . 'users/js/password-view.js') ?>"></script>
<?php // ELAN: start location picker script ?>
<link rel="stylesheet" href="<?= $us_url_root ?>app/assets/css/location-picker.min.css?v=<?= ASSET_VERSION ?>">
<script src="<?= $us_url_root ?>app/assets/js/location-picker.min.js?v=<?= ASSET_VERSION ?>"></script>
<script nonce="<?= htmlspecialchars($userspice_nonce ?? '', ENT_QUOTES, 'UTF-8') ?>">
  $(document).ready(function() {
    const pickerId = 'location-picker-settings';
    new LocationPicker({
      containerId: pickerId,
      csrfToken: <?= safeJsonEncodeForJs(Token::generate()) ?>,
      urlRoot: <?= safeJsonEncodeForJs($us_url_root) ?>,
      showGPS: true,
      required: true
    });

    const current = {
      city: <?= safeJsonEncodeForJs($profiledetails->city) ?>,
      state: <?= safeJsonEncodeForJs($profiledetails->state) ?>,
      country: <?= safeJsonEncodeForJs($profiledetails->country) ?>,
      lat: <?= safeJsonEncodeForJs($profiledetails->lat) ?>,
      lon: <?= safeJsonEncodeForJs($profiledetails->lon) ?>
    };
    if (!current.city || !current.country) {
      return;
    }
    const displayText = [current.city, current.state, current.country].filter(Boolean).join(', ');
    document.getElementById(pickerId + '-input').value = displayText;
    if (!current.lat || !current.lon) {
      return;
    }
    Object.keys(current).forEach(function(field) {
      document.getElementById(pickerId + '-' + field).value = current[field];
    });
    document.getElementById(pickerId + '-selected-text').textContent = displayText;
    document.getElementById(pickerId + '-coords').textContent = current.lat + ', ' + current.lon;
    document.getElementById(pickerId + '-selected').classList.remove('d-none');
  });
</script>
<?php // ELAN: end location picker script ?>
<?php require_once $abs_us_root . $us_url_root . 'users/includes/html_footer.php'; ?>