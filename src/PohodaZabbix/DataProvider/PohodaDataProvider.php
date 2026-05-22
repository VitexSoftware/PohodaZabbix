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

namespace VitexSoftware\PohodaZabbix\DataProvider;

use Ease\Shared;
use mServer\Bank;
use mServer\Invoice;
use VitexSoftware\DigestModules\Core\DataProviderInterface;

/**
 * Minimal Pohoda data provider for Zabbix metric collection.
 *
 * Fetches only invoices and bank statements — the two entity types
 * required by the Zabbix digest modules. Contacts and products are
 * not supported; those belong in the reporting (Pohoda-Digest) project.
 *
 * Bank statements are fetched via raw XML to capture attachment metadata
 * (files, URL addresses) that the standard processBank() pipeline discards.
 *
 * @author Vítězslav Dvořák <info@vitexsoftware.cz>
 */
class PohodaDataProvider implements DataProviderInterface
{
    /** Filter by attachment presence: true = has attachment, false = no attachment. */
    public const FILTER_HAS_ATTACHMENT = 'has_attachment';

    private array $connectionInfo;

    public function __construct(array $config = [])
    {
        if (empty($config)) {
            Shared::init(['POHODA_URL', 'POHODA_USERNAME', 'POHODA_PASSWORD', 'POHODA_ICO']);
            $config = [
                'url'      => Shared::cfg('POHODA_URL'),
                'username' => Shared::cfg('POHODA_USERNAME'),
                'password' => Shared::cfg('POHODA_PASSWORD'),
                'ico'      => Shared::cfg('POHODA_ICO'),
            ];
        }

        $this->connectionInfo = $config;
    }

    /**
     * {@inheritDoc}
     */
    public function getData(string $entity, array $conditions = [], array $columns = []): array
    {
        [$filter, $postFilters] = $this->buildConditions($conditions);

        $raw = match ($entity) {
            DataProviderInterface::ENTITY_OUTCOMING_INVOICES => self::fetchInvoices($filter, 'issuedInvoice'),
            DataProviderInterface::ENTITY_INCOMING_INVOICES  => self::fetchInvoices($filter, 'receivedInvoice'),
            DataProviderInterface::ENTITY_BANK_STATEMENTS    => self::fetchBankStatements($filter),
            default => [],
        };

        foreach ($postFilters as $fn) {
            $raw = array_values(array_filter($raw, $fn));
        }

        $limit = isset($conditions[DataProviderInterface::FILTER_LIMIT])
            ? (int) $conditions[DataProviderInterface::FILTER_LIMIT]
            : 0;

        return $limit > 0 ? \array_slice($raw, 0, $limit) : $raw;
    }

    /**
     * {@inheritDoc}
     */
    public function testConnection(): bool
    {
        try {
            return (new Invoice())->isOnline();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * {@inheritDoc}
     */
    public function getSystemName(): string
    {
        return 'pohoda';
    }

    /**
     * {@inheritDoc}
     */
    public function getSupportedEntities(): array
    {
        return [
            DataProviderInterface::ENTITY_OUTCOMING_INVOICES,
            DataProviderInterface::ENTITY_INCOMING_INVOICES,
            DataProviderInterface::ENTITY_BANK_STATEMENTS,
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function supportsFeature(string $feature): bool
    {
        return \in_array($feature, [
            'date_filtering', 'payment_status', 'document_types',
            'multi_currency', 'overdue_tracking', 'attachment_tracking',
        ], true);
    }

    /**
     * {@inheritDoc}
     */
    public function getCompanyInfo(): array
    {
        return [
            'name'       => $this->connectionInfo['ico'] ?? 'Pohoda',
            'ico'        => $this->connectionInfo['ico'] ?? '',
            'system'     => 'Pohoda',
            'server_url' => $this->connectionInfo['url'] ?? '',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function formatDate(\DateTime $date): string
    {
        return $date->format('Y-m-d');
    }

    /**
     * {@inheritDoc}
     */
    public function formatDatePeriod(string $column, \DatePeriod $period): string
    {
        return 'dateFrom=' . $this->formatDate($period->getStartDate())
             . '&dateTill=' . $this->formatDate($period->getEndDate());
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function buildConditions(array $conditions): array
    {
        $filter      = [];
        $postFilters = [];

        foreach ($conditions as $key => $value) {
            switch ($key) {
                case DataProviderInterface::FILTER_DATE_PERIOD:
                    if (\is_array($value) && ($value['period'] ?? null) instanceof \DatePeriod) {
                        $filter['dateFrom']  = $this->formatDate($value['period']->getStartDate());
                        $filter['dateTill']  = $this->formatDate($value['period']->getEndDate());
                    }

                    break;

                case DataProviderInterface::FILTER_CANCELLED:
                    $want = (bool) $value;
                    $postFilters[] = static fn (array $r): bool =>
                        ($r[DataProviderInterface::FIELD_CANCELLED] ?? false) === $want;

                    break;

                case DataProviderInterface::FILTER_OVERDUE:
                    if ($value) {
                        $today = date('Y-m-d');
                        $postFilters[] = static function (array $r) use ($today): bool {
                            $due = $r[DataProviderInterface::FIELD_DUE_DATE] ?? '';

                            return $due !== '' && $due < $today;
                        };
                    }

                    break;

                case DataProviderInterface::FILTER_PAYMENT_STATUS:
                    $want = (string) $value;
                    $postFilters[] = static function (array $r) use ($want): bool {
                        $status = $r[DataProviderInterface::FIELD_PAYMENT_STATUS] ?? '';

                        return match ($want) {
                            DataProviderInterface::PAYMENT_STATUS_UNPAID_OR_PARTIAL =>
                                $status === DataProviderInterface::PAYMENT_STATUS_UNPAID
                                || $status === DataProviderInterface::PAYMENT_STATUS_PARTIAL,
                            default => $status === $want,
                        };
                    };

                    break;

                case DataProviderInterface::FILTER_PAYMENT_DIRECTION:
                    $want = (string) $value;
                    $postFilters[] = static fn (array $r): bool =>
                        ($r[DataProviderInterface::FIELD_DIRECTION] ?? '') === $want;

                    break;

                case DataProviderInterface::FILTER_MATCHED:
                    $want = (bool) $value;
                    $postFilters[] = static fn (array $r): bool =>
                        ($r[DataProviderInterface::FIELD_MATCHED] ?? false) === $want;

                    break;

                case DataProviderInterface::FILTER_ACCOUNTED:
                    $want = (bool) $value;
                    $postFilters[] = static fn (array $r): bool =>
                        ($r[DataProviderInterface::FIELD_ACCOUNTED] ?? false) === $want;

                    break;

                case DataProviderInterface::FILTER_EXCLUDE_DOCUMENT_TYPE:
                    $exclude = (string) $value;
                    $postFilters[] = static fn (array $r): bool =>
                        ($r[DataProviderInterface::FIELD_DOCUMENT_TYPE] ?? '') !== $exclude;

                    break;

                case self::FILTER_HAS_ATTACHMENT:
                    $want = (bool) $value;
                    $postFilters[] = static fn (array $r): bool =>
                        ($r['has_attachment'] ?? false) === $want;

                    break;

                case DataProviderInterface::FILTER_LIMIT:
                    break;
            }
        }

        return [$filter, $postFilters];
    }

    private static function fetchInvoices(array $filter, string $invoiceType): array
    {
        try {
            $raw = (new Invoice())->loadFromPohoda($filter);

            return \is_array($raw)
                ? array_map(static fn (array $inv) => self::normalizeInvoice($inv, $invoiceType), $raw)
                : [];
        } catch (\Exception $e) {
            error_log('Pohoda invoice fetch error: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Fetch bank statements from Pohoda via raw XML to capture attachment metadata.
     *
     * The standard getColumnsFromPohoda() pipeline discards the <bnk:attachments>
     * section; parsing the raw response preserves it so callers can filter by
     * has_attachment.
     *
     * Any non-2xx response (e.g. HTTP 500 — mServer internal error, data file not
     * open, authentication failure) is thrown as \RuntimeException so the calling
     * module can report success=false and the DigestFeeder can set mserver_ok=0.
     *
     * @throws \RuntimeException on HTTP error from the mServer
     */
    private static function fetchBankStatements(array $filter): array
    {
        $bankClient = new Bank();
        $rawXml     = $bankClient->getPohodaXML($filter ?: null);

        if ($rawXml === null) {
            $code = $bankClient->lastResponseCode ?? 0;
            $msg  = $bankClient->lastResponseMessage ?? '';
            throw new \RuntimeException(
                sprintf('Pohoda mServer error (HTTP %d)%s', $code, $msg !== '' ? ': ' . $msg : ''),
                $code,
            );
        }

        return self::parseBankXml($rawXml);
    }

    /**
     * Parse the raw mServer XML response for bank records.
     *
     * Uses local-name() XPath predicates to remain namespace-agnostic.
     *
     * @return array<array<string,mixed>>
     */
    private static function parseBankXml(string $rawXml): array
    {
        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($rawXml, 'SimpleXMLElement', \LIBXML_NOCDATA);
        libxml_use_internal_errors(false);

        if ($xml === false) {
            return [];
        }

        $bankNodes = $xml->xpath('//*[local-name()="bank"][@version]');

        if (!\is_array($bankNodes) || $bankNodes === []) {
            return [];
        }

        $results = [];

        foreach ($bankNodes as $bankNode) {
            $record = self::normalizeBankNode($bankNode);

            if ($record !== null) {
                $results[] = $record;
            }
        }

        return $results;
    }

    /**
     * Normalize a single <lst:bank> SimpleXML node into a neutral field array.
     *
     * @return array<string,mixed>|null
     */
    private static function normalizeBankNode(\SimpleXMLElement $bankNode): ?array
    {
        $headers = $bankNode->xpath('.//*[local-name()="bankHeader"]');

        if (empty($headers)) {
            return null;
        }

        $header = $headers[0];

        // Scalar field extractor: returns first text match within $ctx
        $get = static function (string $localName, ?\SimpleXMLElement $ctx = null) use ($header): string {
            $nodes = ($ctx ?? $header)->xpath('.//*[local-name()="' . $localName . '"]');

            return $nodes ? (string) $nodes[0] : '';
        };

        // ── Amounts from bankSummary ─────────────────────────────────────────
        $amount        = 0.0;
        $amountForeign = 0.0;
        $currency      = 'CZK';

        $summaries = $bankNode->xpath('.//*[local-name()="bankSummary"]');

        if (!empty($summaries)) {
            $summary = $summaries[0];

            // Home currency amount (signed: positive = income, negative = expense)
            $homeNodes = $summary->xpath('.//*[local-name()="homeCurrency"]');

            if (!empty($homeNodes)) {
                $priceNodes = $homeNodes[0]->xpath('.//*[local-name()="priceNone" or local-name()="price"]');
                $amount     = $priceNodes ? (float) $priceNodes[0] : 0.0;
            }

            // Foreign currency
            $foreignNodes = $summary->xpath('.//*[local-name()="foreignCurrency"]');

            if (!empty($foreignNodes)) {
                $foreign = $foreignNodes[0];

                $idsNodes = $foreign->xpath('.//*[local-name()="currency"]/*[local-name()="ids"]');

                if (!empty($idsNodes)) {
                    $currency = (string) $idsNodes[0];
                }

                $priceNodes    = $foreign->xpath('.//*[local-name()="priceSum" or local-name()="priceNone" or local-name()="price"]');
                $amountForeign = $priceNodes ? (float) $priceNodes[0] : 0.0;
            }
        }

        // ── Partner name ─────────────────────────────────────────────────────
        $company      = '';
        $partnerNodes = $header->xpath('.//*[local-name()="partnerIdentity"]');

        if (!empty($partnerNodes)) {
            $nameNodes = $partnerNodes[0]->xpath('.//*[local-name()="name"]');
            $company   = !empty($nameNodes) ? (string) $nameNodes[0] : '';
        }

        // ── Pohoda bank account (company's own account, not partner's) ───────
        $bankAccount  = '';
        $accountNodes = $header->xpath('./*[local-name()="account"]');

        if (!empty($accountNodes)) {
            $idsNodes    = $accountNodes[0]->xpath('.//*[local-name()="ids"]');
            $bankAccount = !empty($idsNodes) ? (string) $idsNodes[0] : '';
        }

        // ── Accounted / matched flags ─────────────────────────────────────────
        // Pohoda returns these in linkedDocuments or liquidation sections;
        // default to false when not present in the export.
        $accountingNodes = $bankNode->xpath('.//*[local-name()="accountingDocument"]');
        $pairedNodes     = $bankNode->xpath('.//*[local-name()="paired"]');
        $accounted       = !empty($accountingNodes) && strtolower((string) $accountingNodes[0]) !== 'false';
        $matched         = !empty($pairedNodes) && strtolower((string) $pairedNodes[0]) !== 'false';

        // ── Attachment detection ─────────────────────────────────────────────
        // has_attachment = true when <attachments> contains at least one
        // <files><file>…</file></files> element OR one <urlAddress> element.
        $hasAttachment     = false;
        $attachmentSection = $bankNode->xpath('.//*[local-name()="attachments"]');

        if (!empty($attachmentSection)) {
            $att      = $attachmentSection[0];
            $fileNodes = $att->xpath('.//*[local-name()="file"]');
            $urlNodes  = $att->xpath('.//*[local-name()="urlAddress"]');
            $hasAttachment = !empty($fileNodes) || !empty($urlNodes);
        }

        return [
            DataProviderInterface::FIELD_CODE                 => $get('number'),
            DataProviderInterface::FIELD_DATE                 => $get('dateStatement'),
            DataProviderInterface::FIELD_COMPANY              => $company,
            DataProviderInterface::FIELD_DESCRIPTION          => $get('text') ?: $get('note'),
            DataProviderInterface::FIELD_BANK_ACCOUNT         => $bankAccount,
            DataProviderInterface::FIELD_CURRENCY             => $currency,
            DataProviderInterface::FIELD_TOTAL_AMOUNT         => abs($amount),
            DataProviderInterface::FIELD_TOTAL_AMOUNT_FOREIGN => abs($amountForeign),
            DataProviderInterface::FIELD_DIRECTION            => $amount >= 0
                ? DataProviderInterface::DIRECTION_INCOMING
                : DataProviderInterface::DIRECTION_OUTGOING,
            DataProviderInterface::FIELD_CANCELLED            => false,
            DataProviderInterface::FIELD_ACCOUNTED            => $accounted,
            DataProviderInterface::FIELD_MATCHED              => $matched,
            'has_attachment'                                   => $hasAttachment,
        ];
    }

    private static function normalizeInvoice(array $inv, string $invoiceType): array
    {
        $home    = $inv['homeCurrency']    ?? [];
        $foreign = $inv['foreignCurrency'] ?? [];
        $address = $inv['partnerIdentity']['address'] ?? $inv['address'] ?? [];
        $total   = self::amount($home);
        $paid    = (float) ($inv['paidAmount'] ?? $inv['paid'] ?? 0);

        return [
            DataProviderInterface::FIELD_CODE                    => (string) ($inv['number'] ?? ''),
            DataProviderInterface::FIELD_COMPANY                 => (string) ($address['name'] ?? ''),
            DataProviderInterface::FIELD_CURRENCY                => self::currency($home ?: $foreign),
            DataProviderInterface::FIELD_DUE_DATE                => (string) ($inv['dateDue'] ?? $inv['dueDate'] ?? ''),
            DataProviderInterface::FIELD_TOTAL_AMOUNT            => $total,
            DataProviderInterface::FIELD_TOTAL_AMOUNT_FOREIGN    => self::amount($foreign),
            DataProviderInterface::FIELD_DEPOSIT_AMOUNT          => (float) ($inv['depositAmount']        ?? 0),
            DataProviderInterface::FIELD_DEPOSIT_AMOUNT_FOREIGN  => (float) ($inv['depositAmountForeign'] ?? 0),
            DataProviderInterface::FIELD_REMAINING_AMOUNT        => max(0.0, $total - $paid),
            DataProviderInterface::FIELD_REMAINING_AMOUNT_FOREIGN => 0.0,
            DataProviderInterface::FIELD_PAYMENT_STATUS          => self::paymentStatus($total, $paid),
            DataProviderInterface::FIELD_DOCUMENT_TYPE           => self::documentType(
                (string) ($inv['invoiceType'] ?? $inv['documentType'] ?? $invoiceType),
            ),
            DataProviderInterface::FIELD_CANCELLED               =>
                strtolower((string) ($inv['state'] ?? '')) === 'cancelled',
        ];
    }

    private static function amount(array $data): float
    {
        return (float) ($data['priceNone'] ?? $data['price'] ?? $data['amount'] ?? 0);
    }

    private static function currency(array $data): string
    {
        $code = $data['currency']['ids'] ?? $data['currency'] ?? '';

        return (\is_string($code) && $code !== '') ? $code : 'CZK';
    }

    private static function paymentStatus(float $total, float $paid): string
    {
        $remaining = max(0.0, $total - $paid);

        if ($remaining <= 0.0) {
            return DataProviderInterface::PAYMENT_STATUS_PAID;
        }

        return $paid > 0.0
            ? DataProviderInterface::PAYMENT_STATUS_PARTIAL
            : DataProviderInterface::PAYMENT_STATUS_UNPAID;
    }

    private static function documentType(string $raw): string
    {
        return match (strtolower($raw)) {
            'advanceinvoice', 'proforma', 'deposit'      => DataProviderInterface::DOCUMENT_TYPE_PROFORMA,
            'creditnote', 'credit', 'dobropis'           => DataProviderInterface::DOCUMENT_TYPE_CREDIT_NOTE,
            'issuedinvoice', 'receivedinvoice', 'invoice' => DataProviderInterface::DOCUMENT_TYPE_INVOICE,
            default => $raw,
        };
    }
}
