<?php

declare(strict_types=1);

namespace App\Domains\Conversation\Enums;

use Fapost\Foundation\Messaging\DeliveryReceiptStatus;

/**
 * Delivery state of a logged message. Inbound rows are always {@see self::Received};
 * outbound rows progress through queued → sent → delivered → read (or failed).
 * Transitions only go forward ({@see self::precededBy()}); failed is terminal and is
 * only reachable before the message was delivered. Provider support varies: some
 * providers give no read receipts, so outbound stays at {@see self::Sent}; others
 * report delivered/read through their connector's delivery receipts.
 */
enum DeliveryStatus: string
{
    case Received  = 'received';
    case Queued    = 'queued';
    case Sent      = 'sent';
    case Delivered = 'delivered';
    case Read      = 'read';
    case Failed    = 'failed';

    public static function fromReceipt(DeliveryReceiptStatus $status): self
    {
        return match ($status) {
            DeliveryReceiptStatus::Sent      => self::Sent,
            DeliveryReceiptStatus::Delivered => self::Delivered,
            DeliveryReceiptStatus::Read      => self::Read,
            DeliveryReceiptStatus::Failed    => self::Failed,
        };
    }

    /**
     * The statuses a row may move from into this one. Empty for statuses a
     * receipt never applies ({@see self::Received}, {@see self::Queued}).
     *
     * @return list<self>
     */
    public function precededBy(): array
    {
        return match ($this) {
            self::Sent                   => [self::Queued],
            self::Delivered              => [self::Queued, self::Sent],
            self::Read                   => [self::Queued, self::Sent, self::Delivered],
            self::Failed                 => [self::Queued, self::Sent],
            self::Received, self::Queued => [],
        };
    }
}
