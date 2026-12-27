<?php

declare(strict_types=1);

namespace ElanRegistry;

use ElanRegistry\Exceptions\CarDatabaseException;
use ElanRegistry\Exceptions\OwnerDatabaseException;
use ElanRegistry\Exceptions\OwnerUpdateException;
use ElanRegistry\Exceptions\OwnerValidationException;

/**
 * The owner contact save rules of the account settings page
 * (usersc/user_settings.php).
 *
 * The upstream page code does not know the profile or the cars. This class
 * writes the owner contact fields through Owner, which also copies them to the
 * owner's cars. A website clear is a direct profiles write.
 *
 * @author Jim Boone
 */
final class AccountContactSaver
{
    /** The longest city, state, or country, in bytes. */
    private const int LOCATION_MAX_LENGTH = 100;

    /** profiles.website and cars.website hold 100 characters. */
    private const int WEBSITE_MAX_LENGTH = 100;

    /**
     * @param DatabaseInterface $db Database handle, also given to Owner
     */
    public function __construct(private readonly DatabaseInterface $db)
    {
    }

    /**
     * Errors for a changed name that is over the Owner limit.
     *
     * Owner rejects a name over its limit. The page must reject a longer new
     * name before upstream writes it to users.
     *
     * @param object      $sessionUser The session user row, with fname and lname
     * @param string|null $fname       Submitted first name, trimmed; null when absent
     * @param string|null $lname       Submitted last name, trimmed; null when absent
     * @return array<string, string> Field name => error message
     */
    public static function nameErrors(object $sessionUser, ?string $fname, ?string $lname): array
    {
        $errors = [];
        $names = ['fname' => [$fname, 'GEN_FNAME'], 'lname' => [$lname, 'GEN_LNAME']];
        foreach ($names as $field => [$name, $label]) {
            if ($name !== null && $name !== $sessionUser->$field && mb_strlen($name) > Owner::NAME_MAX_LENGTH) {
                $errors[$field] = lang($label) . ' must be ' . Owner::NAME_MAX_LENGTH . ' characters or less.';
            }
        }

        return $errors;
    }

    /**
     * Save the owner contact fields and copy them to the owner's cars.
     *
     * Call this after the upstream code saved the users row.
     *
     * @param int    $ownerId     User ID of the owner
     * @param object $sessionUser The users row as it was before this request
     * @param object $profile     The profiles row of $ownerId, with id, city, state, country, and website
     * @param array{
     *     fname: string|null,
     *     lname: string|null,
     *     email: string|null,
     *     city: string|null,
     *     state: string|null,
     *     country: string|null,
     *     lat: string|null,
     *     lon: string|null,
     *     website: string|null
     * } $input Submitted values, raw and untrimmed; null when absent or an array
     * @return array{successes: list<string>, errors: list<string>}
     */
    public function save(int $ownerId, object $sessionUser, object $profile, array $input): array
    {
        $location = $this->locationChange($profile, $input);
        $website = $this->websiteChange($ownerId, $profile, $input['website']);

        $written = $this->write(
            $ownerId,
            (int) $profile->id,
            array_merge($this->accountFields($ownerId, $sessionUser, $input), $location['fields'], $website['fields']),
            array_merge($location['successes'], $website['successes']),
            $website['clear']
        );

        return [
            'successes' => $written['successes'],
            'errors' => array_merge($location['errors'], $website['errors'], $written['errors']),
        ];
    }

    /**
     * The name and email fields that upstream changed in this request.
     *
     * Upstream stored the names HTML-encoded, so store the raw text. A direct
     * email change is raw already, but the cars need it. A staged email change
     * writes only email_new, so users.email is unchanged here and an
     * unconfirmed address never reaches a car.
     *
     * @param int    $ownerId     User ID of the owner
     * @param object $sessionUser The users row as it was before this request
     * @param array{fname: string|null, lname: string|null, email: string|null} $input Untrimmed values
     * @return array<string, string> Changed columns
     */
    private function accountFields(int $ownerId, object $sessionUser, array $input): array
    {
        /** @var \stdClass $storedUser */
        $storedUser = $this->db->query('SELECT fname, lname, email FROM users WHERE id = ?', [$ownerId])->first();

        $fields = [];
        if ($storedUser->fname != $sessionUser->fname) {
            $fields['fname'] = ucfirst(trim($input['fname'] ?? ''));
        }
        if ($storedUser->lname != $sessionUser->lname) {
            $fields['lname'] = ucfirst(trim($input['lname'] ?? ''));
        }
        if ($storedUser->email != $sessionUser->email) {
            $fields['email'] = trim($input['email'] ?? '');
        }

        return $fields;
    }

    /**
     * The location fields to write, when the submitted location is new and valid.
     *
     * The location picker can post an empty city and country, for example when
     * no result is selected. Keep the stored location then.
     *
     * @param object $profile The profiles row
     * @param array{
     *     city: string|null,
     *     state: string|null,
     *     country: string|null,
     *     lat: string|null,
     *     lon: string|null
     * } $input Untrimmed values
     * @return array{fields: array<string, string>, successes: list<string>, errors: list<string>}
     */
    private function locationChange(object $profile, array $input): array
    {
        $result = ['fields' => [], 'successes' => [], 'errors' => []];

        $newCity = trim($input['city'] ?? '');
        $newState = trim($input['state'] ?? '');
        $newCountry = trim($input['country'] ?? '');
        $locationChanged = $profile->city != $newCity
            || $profile->state != $newState
            || $profile->country != $newCountry;
        if (($newCity === '' && $newCountry === '') || !$locationChanged) {
            return $result;
        }

        // The rules and messages of the upstream Validate class, which reads
        // the untrimmed value and counts bytes.
        foreach (['City' => $input['city'], 'State' => $input['state'], 'Country' => $input['country']] as $display => $value) {
            $length = strlen($value ?? '');
            if ($length === 0) {
                $result['errors'][] = $display . ' ' . lang('GEN_REQ');
            } elseif ($length > self::LOCATION_MAX_LENGTH) {
                $result['errors'][] = "{$display} " . lang('GEN_MAX') . ' ' . self::LOCATION_MAX_LENGTH
                    . ' ' . lang('GEN_CHAR') . ' ' . lang('GEN_REQ');
            }
        }
        if ($result['errors'] !== []) {
            return $result;
        }

        $result['fields'] = [
            'city' => ucfirst($newCity),
            'state' => ucfirst($newState),
            'country' => ucfirst($newCountry),
        ];
        $newLat = trim($input['lat'] ?? '');
        $newLon = trim($input['lon'] ?? '');
        if ($newLat !== '' && $newLon !== '') {
            $result['fields']['lat'] = $newLat;
            $result['fields']['lon'] = $newLon;
            $result['successes'][] = 'Location updated successfully.';
        } else {
            $result['successes'][] = 'Location text updated. Use the location picker to add coordinates for map display.';
        }

        return $result;
    }

    /**
     * The website change: a new URL to write, a clear, or a rejection.
     *
     * @param int         $ownerId User ID of the owner
     * @param object      $profile The profiles row
     * @param string|null $website Untrimmed value; null (no change) is not the same as '' (clear)
     * @return array{fields: array<string, string>, successes: list<string>, errors: list<string>, clear: bool}
     */
    private function websiteChange(int $ownerId, object $profile, ?string $website): array
    {
        $result = ['fields' => [], 'successes' => [], 'errors' => [], 'clear' => false];

        $newWebsite = $website === null ? null : trim($website);
        if ($newWebsite === null || $profile->website == $newWebsite) {
            return $result;
        }

        // Remove the characters that are not legal in a URL.
        $websiteUrl = (string) preg_replace('/[^a-zA-Z0-9\-._~:\/?#\[\]@!$&\'()*+,;=%]/', '', $newWebsite);
        $websiteScheme = strtolower((string) parse_url($websiteUrl, PHP_URL_SCHEME));
        if ($newWebsite === '') {
            $result['clear'] = true;
        } elseif (strlen($websiteUrl) > self::WEBSITE_MAX_LENGTH) {
            $result['errors'][] = 'Website URL must be ' . self::WEBSITE_MAX_LENGTH . ' characters or less.';
        } elseif (!filter_var($websiteUrl, FILTER_VALIDATE_URL)) {
            $result['errors'][] = 'Website URL must start with http:// or https:// (e.g. https://example.com)';
            logger($ownerId, LogCategories::LOG_CATEGORY_VALIDATION_ERROR, "Invalid website URL rejected for user {$ownerId}");
        } elseif (!in_array($websiteScheme, ['http', 'https'], true)) {
            $result['errors'][] = 'Website URL must use http:// or https:// (e.g. https://example.com)';
            logger($ownerId, LogCategories::LOG_CATEGORY_SECURITY, "Non-http/https website scheme rejected for user {$ownerId}: scheme='{$websiteScheme}'");
        } else {
            $result['fields']['website'] = $websiteUrl;
            $result['successes'][] = 'Website updated.';
        }

        return $result;
    }

    /**
     * Write the changes and report the car sync.
     *
     * @param int                   $ownerId        User ID of the owner
     * @param int                   $profileId      profiles.id of the owner
     * @param array<string, string> $ownerFields    Columns to write through Owner
     * @param list<string>          $fieldSuccesses Messages to report when $ownerFields is written
     * @param bool                  $clearWebsite   Whether to clear the website
     * @return array{successes: list<string>, errors: list<string>}
     */
    private function write(int $ownerId, int $profileId, array $ownerFields, array $fieldSuccesses, bool $clearWebsite): array
    {
        $successes = [];
        $errors = [];

        // No "try again": after a failed car sync, a second submit finds no
        // change and copies nothing.
        $partialSaveMessage = 'Some of your changes may not be saved or copied to your cars. Check your details and contact support.';
        try {
            $syncResult = null;
            if ($ownerFields !== []) {
                $syncResult = (new Owner($ownerId, $this->db))->updateProfileAndSync($ownerFields);
                $successes = $fieldSuccesses;
            }
            if ($clearWebsite) {
                // Owner::update() drops empty values, so it cannot clear the
                // website. If the write above throws, the website stays as it
                // was. This sync covers all fields.
                if ($this->db->update('profiles', $profileId, ['website' => ''])) {
                    $successes[] = 'Website removed.';
                    logger($ownerId, LogCategories::LOG_CATEGORY_USER, "Website removed by user {$ownerId}");
                    $syncResult = (new Owner($ownerId, $this->db))->syncOwnerFieldsToCars();
                } else {
                    $errors[] = 'Failed to remove website. Please try again.';
                    logger($ownerId, LogCategories::LOG_CATEGORY_DATABASE_ERROR, "Failed to clear website for user {$ownerId}: " . $this->db->errorString());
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
                // A skip-only result shows no message. The owner cannot act on
                // a car that is no longer theirs.
                $successes[] = "Owner details synchronized to {$syncResult->updatedCount()} car(s).";
            }
        } catch (OwnerValidationException | OwnerUpdateException $e) {
            // Owner wrote nothing. Upstream can have saved a name or an email already.
            logger($ownerId, $e->getLogCategory(), "user_settings.php: owner profile update failed for user {$ownerId}: " . $e->getMessage());
            $errors[] = array_intersect_key($ownerFields, ['fname' => 0, 'lname' => 0, 'email' => 0]) === []
                ? $e->getUserMessage()
                : $partialSaveMessage;
        } catch (OwnerDatabaseException | CarDatabaseException $e) {
            // The load or the car sync failed. The profile can be saved
            // already, so the message must not say that nothing was saved.
            logger($ownerId, LogCategories::LOG_CATEGORY_DATABASE_ERROR, "user_settings.php: owner load or car sync failed for user {$ownerId}: " . $e->getMessage());
            $errors[] = $partialSaveMessage;
        }

        return ['successes' => $successes, 'errors' => $errors];
    }
}
