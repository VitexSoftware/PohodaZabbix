<?php

declare(strict_types=1);

/**
 * This file is part of the pohoda-zabbix package
 *
 * https://github.com/VitexSoftware/pohoda-zabbix
 *
 * (c) Vítězslav Dvořák <info@vitexsoftware.cz>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace VitexSoftware\PohodaZabbix\Modules;

use VitexSoftware\DigestModules\Core\AbstractModule;
use VitexSoftware\DigestModules\Core\DataProviderInterface;
use VitexSoftware\DigestModules\Core\ZabbixOutputInterface;
use VitexSoftware\PohodaZabbix\DataProvider\PohodaDataProvider;

/**
 * Bank transactions without attachment module.
 *
 * Identifies bank transactions that have no attached document —
 * neither a PDF file nor a URL link (e.g. SharePoint).
 *
 * Requires the data provider to support the 'attachment_tracking' feature,
 * which in practice means PohodaDataProvider (raw XML fetch).
 *
 * @author Vítězslav Dvořák <info@vitexsoftware.cz>
 */
class BankWithoutAttachment extends AbstractModule implements ZabbixOutputInterface
{
    protected string $moduleName = 'bank_without_attachment';
    protected string $heading = 'Bank transactions without attachment';
    protected string $description = 'Bank movements missing a PDF document or URL attachment';
    protected array $requiredFeatures = ['date_filtering', 'attachment_tracking'];

    /**
     * {@inheritDoc}
     */
    public function process(DataProviderInterface $provider, \DatePeriod $period): array
    {
        try {
            $transactions = $provider->getData(
                DataProviderInterface::ENTITY_BANK_STATEMENTS,
                [
                    DataProviderInterface::FILTER_DATE_PERIOD => [
                        'column' => DataProviderInterface::DATE_COLUMN_ISSUE_DATE,
                        'period' => $period,
                    ],
                    DataProviderInterface::FILTER_CANCELLED      => false,
                    PohodaDataProvider::FILTER_HAS_ATTACHMENT    => false,
                    DataProviderInterface::FILTER_LIMIT          => 0,
                ],
            );

            $list = [];

            foreach ($transactions as $tx) {
                $list[] = [
                    'code'        => $tx[DataProviderInterface::FIELD_CODE] ?? '',
                    'date'        => $tx[DataProviderInterface::FIELD_DATE] ?? '',
                    'company'     => $tx[DataProviderInterface::FIELD_COMPANY] ?? '',
                    'description' => $tx[DataProviderInterface::FIELD_DESCRIPTION] ?? '',
                    'direction'   => $tx[DataProviderInterface::FIELD_DIRECTION] ?? '',
                    'amount'      => $this->formatCurrency(
                        (float) ($tx[DataProviderInterface::FIELD_TOTAL_AMOUNT] ?? 0),
                        (string) ($tx[DataProviderInterface::FIELD_CURRENCY] ?? 'CZK'),
                    ),
                ];
            }

            return $this->createResult($period, true, [
                'summary' => ['total_count' => \count($transactions)],
                'transactions' => $list,
            ], [
                'provider' => $provider->getSystemName(),
            ]);
        } catch (\Throwable $e) {
            return $this->createResult($period, false, [], [
                'provider' => $provider->getSystemName(),
                'error'    => $e->getMessage(),
            ]);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function toZabbixItems(array $processedData): array
    {
        $summary = ($processedData['data'] ?? [])['summary'] ?? [];

        return [
            'bank_without_attachment.count' => $summary['total_count'] ?? 0,
        ];
    }
}
