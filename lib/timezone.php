<?php

function chicago_to_utc(string $localInput): ?string {
    $dt = DateTime::createFromFormat(
        'Y-m-d\TH:i',
        $localInput,
        new DateTimeZone('America/Chicago')
    );
    if ($dt === false) {
        return null;
    }
    $dt->setTimezone(new DateTimeZone('UTC'));
    return $dt->format('Y-m-d H:i:s');
}

function utc_to_chicago_display(string $utcStored): string {
    $dt = DateTime::createFromFormat(
        'Y-m-d H:i:s',
        $utcStored,
        new DateTimeZone('UTC')
    );
    if ($dt === false) {
        return $utcStored;
    }
    $dt->setTimezone(new DateTimeZone('America/Chicago'));
    return $dt->format('Y-m-d H:i T');
}
