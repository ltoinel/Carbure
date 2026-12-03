<?php

/**
 * Lab.php
 *
 * Experimental options of the instance, off by default (administrators): for now the
 * check of the labels of the transactions against ScamPrint (Carbure\Lib\ScamPrint).
 *
 * @author     Ludovic Toinel
 * @copyright  2026 Carbure App
 */

namespace Carbure\Resources;

use Carbure\Lib\ApiRoute;
use Carbure\Lib\Jwt;
use Carbure\Lib\Logger;
use Carbure\Lib\ScamPrint;

final class Lab {

    /**
     * State of the lab options (administrators); the referential of ScamPrint is
     * downloaded again first when the option is on and its last download is a day old.
     *
     * @return array{scamprint: array{enabled: bool, source: string, version: int|string|null, updated_at: string|null, entries: int, checked_at: string|null, error: string|null}}
     *               scamprint: enabled, source (page of the referential), version and updated_at
     *               (of the referential kept, null if none), entries (label entries used),
     *               checked_at (last download), error (of the last download, null if it worked)
     */
    #[ApiRoute('/lab', method: 'GET', admin: true)]
    public static function get(): array
    {
        ScamPrint::refresh();
        return ['scamprint' => ScamPrint::status()];
    }

    /**
     * Turn a lab option on or off (administrators): only the options sent are changed.
     * ScamPrint turned on downloads its referential at once.
     *
     * @param bool|int|string|null $scamprint True to check the labels against ScamPrint (or "true", "1"...)
     * @return array<string, mixed> The state, as GET /lab
     */
    #[ApiRoute('/lab', method: 'PUT', admin: true, changes: ['transactions'])]
    public static function update(bool|int|string|null $scamprint = null): array
    {
        if ($scamprint !== null) {
            $enabled = filter_var($scamprint, FILTER_VALIDATE_BOOLEAN);
            ScamPrint::setEnabled($enabled);
            Logger::warn("Lab option ScamPrint turned " . ($enabled ? 'on' : 'off') . " by user " . Jwt::getUserIdFromToken());
        }
        return ['scamprint' => ScamPrint::status()];
    }

    /**
     * What the household needs to show a transaction flagged by ScamPrint: whether the
     * option is on, the page of the referential and where to report a fraud.
     *
     * @return array{enabled: bool, source: string, resources: list<array{name: string, usage: string, url: string}>}
     */
    #[ApiRoute('/lab/scamprint', method: 'GET')]
    public static function scamprint(): array
    {
        return ScamPrint::resourcesOf();
    }
}
