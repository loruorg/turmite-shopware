<?php

declare(strict_types=1);

namespace Turmite\ShopwarePayment\Installer;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\System\CustomField\CustomFieldTypes;

/**
 * The custom fields that show the payment details in an order.
 */
final class OrderFields
{
    public const INVOICE = 'turmite_payment_invoice_id';
    public const PAYMENT = 'turmite_payment_payment_id';
    public const STATUS = 'turmite_payment_status';
    public const RECEIVED = 'turmite_payment_received';
    public const HASH = 'turmite_payment_transaction';
    public const NOTE = 'turmite_payment_note';

    private const SET = 'turmite_payment';
    private const LABELS = [
        self::INVOICE => ['en-GB' => 'Invoice ID', 'de-DE' => 'Rechnungs-ID'],
        self::PAYMENT => ['en-GB' => 'Payment ID', 'de-DE' => 'Zahlungs-ID'],
        self::STATUS => ['en-GB' => 'Payment status', 'de-DE' => 'Zahlungsstatus'],
        self::RECEIVED => ['en-GB' => 'Amount received', 'de-DE' => 'Erhaltener Betrag'],
        self::HASH => ['en-GB' => 'Last transaction', 'de-DE' => 'Letzte Transaktion'],
        self::NOTE => ['en-GB' => 'Note', 'de-DE' => 'Hinweis'],
    ];

    public function __construct(private readonly EntityRepository $sets)
    {
    }

    public function install(Context $context): void
    {
        if ($this->id($context) !== null) {
            return;
        }
        $fields = [];
        foreach (self::LABELS as $name => $label) {
            $fields[] = [
                'name' => $name,
                'type' => CustomFieldTypes::TEXT,
                'config' => [
                    'label' => $label,
                    'type' => 'text',
                    'componentName' => 'sw-field',
                    'customFieldType' => 'text',
                    'customFieldPosition' => \count($fields) + 1,
                ],
            ];
        }
        $this->sets->create([[
            'name' => self::SET,
            'config' => ['label' => ['en-GB' => 'Turmite', 'de-DE' => 'Turmite'], 'translated' => true],
            'relations' => [['entityName' => 'order']],
            'customFields' => $fields,
        ]], $context);
    }

    public function remove(Context $context): void
    {
        $id = $this->id($context);
        if ($id !== null) {
            $this->sets->delete([['id' => $id]], $context);
        }
    }

    private function id(Context $context): ?string
    {
        return $this->sets->searchIds((new Criteria())->addFilter(new EqualsFilter('name', self::SET)), $context)->firstId();
    }
}
