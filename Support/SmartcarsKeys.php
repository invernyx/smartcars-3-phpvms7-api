<?php

namespace Modules\SmartCARS3phpVMS7Api\Support;

/**
 * The public halves of the keys smartCARS signs its requests to this site with, by key id. They are
 * public on purpose: they can only verify a signature, never make one, so shipping them in the module
 * is safe. A list, so a new key can ship before the old one is retired. While it is empty, no signed
 * request is accepted. Each entry stays on one line, 'key id' => "PEM with \n escapes", which is the
 * form the tool that adds a key writes and the form the module's check reads.
 */
class SmartcarsKeys
{
    public const PUBLIC_KEYS = [
        'airline-convex-prod-2026-12-31c378' => "-----BEGIN PUBLIC KEY-----\nMFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEtPoGchJaQOIRjXzwcKmoLuUTAVs6\nrSYGIBlnH5vGfwBiqeaTIUs2+c76/gdoNbsaNsyLfmblXbW0vwSmkNW9GA==\n-----END PUBLIC KEY-----\n",
    ];
}
