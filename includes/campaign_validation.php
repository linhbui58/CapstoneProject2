<?php

function campaignAllowedStatuses(): array
{
    return ['draft', 'active', 'completed', 'closed'];
}

function parseCampaignDate(string $value): ?DateTimeImmutable
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();

    if ($date === false
        || $date->format('Y-m-d') !== $value
        || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
        return null;
    }

    return $date;
}

/**
 * Validate optional campaign map coordinates without guessing missing values.
 */
function validateCampaignLocation(string $name, string $latitude, string $longitude): array
{
    $name = trim($name);
    $latitude = trim($latitude);
    $longitude = trim($longitude);
    $hasLatitude = $latitude !== '';
    $hasLongitude = $longitude !== '';
    $errors = [];

    if ($hasLatitude !== $hasLongitude) {
        $errors[] = 'Enter both latitude and longitude, or leave both empty.';
    } elseif ($hasLatitude) {
        if (!is_numeric($latitude) || !is_numeric($longitude)
            || !is_finite((float) $latitude) || !is_finite((float) $longitude)
            || (float) $latitude < -90 || (float) $latitude > 90
            || (float) $longitude < -180 || (float) $longitude > 180) {
            $errors[] = 'Latitude must be between -90 and 90 and longitude between -180 and 180.';
        }
        if ($name === '') {
            $errors[] = 'Enter a location name when providing map coordinates.';
        }
    }

    return [
        'errors' => $errors,
        'location_name' => $name !== '' ? $name : null,
        'latitude' => $hasLatitude && is_numeric($latitude) ? $latitude : null,
        'longitude' => $hasLongitude && is_numeric($longitude) ? $longitude : null,
    ];
}
