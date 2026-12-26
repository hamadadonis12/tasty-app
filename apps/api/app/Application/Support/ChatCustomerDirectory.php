<?php

declare(strict_types=1);

namespace App\Application\Support;

/**
 * What a support chat needs to know about its customer (close-out: live
 * support chat).
 *
 * Support owns chats but not customers or orders, and may not read them
 * (docs/architecture/service-boundaries.md). Reporting, which may read every
 * module, answers (App\Application\Reporting\SupportChatCustomers, bound in
 * AppServiceProvider) - the same arrangement as the campaign audience.
 */
interface ChatCustomerDirectory
{
    /**
     * The customer behind a login, with their recent orders, or null when
     * the login is not a customer.
     *
     * @return array{customer_id: string, name: ?string, language: ?string, orders: list<array<string, mixed>>}|null
     */
    public function profile(int $userId): ?array;

    /**
     * The id and reference of one of this customer's own orders, or null.
     *
     * @return array{id: int, public_id: string, reference: string}|null
     */
    public function ownOrder(int $userId, string $orderPublicId): ?array;

    /**
     * Public id and reference of orders by id.
     *
     * @param  list<int>  $orderIds
     * @return array<int, array{public_id: string, reference: string}>
     */
    public function orderReferences(array $orderIds): array;

    /**
     * Customers' names by login id, for the queue.
     *
     * @param  list<int>  $userIds
     * @return array<int, string>
     */
    public function names(array $userIds): array;

    /**
     * Whether a notification can reach this person now: the server has a
     * push service set up, and they have the customer app on a phone that
     * registered for notifications (staging report, S19).
     */
    public function canReceivePush(int $userId): bool;

    /**
     * The login behind a customer, for support writing first; null when the
     * customer has no usable account (none, or deleted).
     */
    public function loginOf(string $customerPublicId): ?int;
}
