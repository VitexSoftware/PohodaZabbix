<?php

declare(strict_types=1);

/**
 * This file is part of the pohoda-zabbix package
 *
 * https://github.com/VitexSoftware/PohodaZabbix
 *
 * (c) Vítězslav Dvořák <info@vitexsoftware.cz>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace VitexSoftware\PohodaZabbix;

/**
 * Pushes a metric to Zabbix via the zabbix_sender CLI tool.
 *
 * Used to report critical failures (e.g. mserver_ok=0) immediately rather
 * than waiting for the next Zabbix polling cycle. Requires ZABBIX_SERVER to
 * be set in the environment; silently skips if not configured.
 *
 * Required env var:
 *   ZABBIX_SERVER — Zabbix server or proxy hostname/IP
 *
 * Optional env vars:
 *   ZABBIX_HOST   — Host name as registered in Zabbix (defaults to system hostname)
 *   ZABBIX_PORT   — Zabbix trapper port (default: 10051)
 */
class ZabbixSender
{
    /**
     * Send a single key=value pair to Zabbix via zabbix_sender.
     *
     * Uses proc_open() with an argument array — no shell interpolation.
     *
     * @param string           $key   Zabbix item key (e.g. 'pohoda.digest.mserver_ok')
     * @param int|float|string $value Item value
     *
     * @return bool True if zabbix_sender exited with code 0
     */
    public static function send(string $key, int|float|string $value): bool
    {
        $server = (string) (getenv('ZABBIX_SERVER') ?: '');

        if ($server === '') {
            return false;
        }

        $host = (string) (getenv('ZABBIX_HOST') ?: gethostname());
        $port = (string) (getenv('ZABBIX_PORT') ?: '10051');

        $args = [
            'zabbix_sender',
            '-z', $server,
            '-p', $port,
            '-s', $host,
            '-k', $key,
            '-o', (string) $value,
        ];

        $proc = proc_open($args, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);

        if (!\is_resource($proc)) {
            return false;
        }

        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($proc) === 0;
    }
}
