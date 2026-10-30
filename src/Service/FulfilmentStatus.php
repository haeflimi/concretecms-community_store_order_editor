<?php
namespace CommunityStoreOrderEditor\Service;

use Concrete\Core\Application\Application;
use Concrete\Core\Config\Repository\Repository;
use Concrete\Core\User\User;
use Concrete\Package\CommunityStore\Src\CommunityStore\Order\Order;
use Concrete\Package\CommunityStore\Src\CommunityStore\Order\OrderEvent;
use Concrete\Package\CommunityStore\Src\CommunityStore\Order\OrderStatus\OrderStatus;
use Concrete\Package\CommunityStore\Src\CommunityStore\Order\OrderStatus\OrderStatusHistory;
use Concrete\Package\CommunityStore\Src\CommunityStore\Product\ProductType\ProductType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Automatic fulfilment status per product type.
 *
 * Community Store gives every order the starting status (e.g. "Awaiting Processing") and never moves it on by itself,
 * even when nothing in the order needs to be handed out or shipped, so the starting status can't serve as a to-do
 * list. Here each product type can name the status its items reach once they are paid (e.g. "Delivered" for
 * tickets); a type without one keeps the normal manual fulfilment. A type can also reach that status already when
 * the order is placed, paid or not (fees, debts: nothing to hand out, the payment state is tracked on its own).
 * An order that still has the starting status moves on only if every item has a rule that applies (paid, or "on
 * placement"); it gets the least advanced of the statuses (status sort order). Items without a product type
 * (free-text lines, deleted or untyped products) use the rule stored under key 0.
 *
 * Meant as a candidate for Community Store itself: there the rules would be columns on ProductType plus a store
 * setting for items without a type, and apply() would run in Order::add() and Order::completePayment(). Nothing here
 * depends on the order editor, so the class can move upstream as is.
 */
class FulfilmentStatus
{
    public const CONFIG_KEY = 'community_store_order_editor.fulfilment.after_payment';
    /** product type IDs whose rule applies when the order is placed, paid or not */
    public const CONFIG_KEY_ON_PLACEMENT = 'community_store_order_editor.fulfilment.on_placement';
    /** rule key for items without a product type */
    public const NO_TYPE = 0;

    private Application $app;
    private Repository $config;
    private EntityManagerInterface $em;

    public function __construct(Application $app, Repository $config, EntityManagerInterface $em)
    {
        $this->app = $app;
        $this->config = $config;
        $this->em = $em;
    }

    /**
     * @return array<int, string> product type ID (0 = no type) => order status handle
     */
    public function getRules(): array
    {
        $rules = [];
        $statuses = OrderStatus::getList();
        foreach ((array) $this->config->get(self::CONFIG_KEY, []) as $ptID => $handle) {
            if (is_string($handle) && isset($statuses[$handle])) {
                $rules[(int) $ptID] = $handle;
            }
        }

        return $rules;
    }

    /**
     * @return int[] product type IDs (0 = no type) whose rule applies on placement already
     */
    public function getOnPlacement(): array
    {
        return array_values(array_intersect(array_map('intval', (array) $this->config->get(self::CONFIG_KEY_ON_PLACEMENT, [])), array_keys($this->getRules())));
    }

    /**
     * @param array<int|string, string|null> $rules product type ID => status handle; empty = manual fulfilment
     * @param array<int|string> $onPlacement product type IDs whose rule applies on placement already
     */
    public function saveRules(array $rules, array $onPlacement = []): void
    {
        $statuses = OrderStatus::getList();
        $clean = [];
        foreach ($rules as $ptID => $handle) {
            if (is_string($handle) && isset($statuses[$handle])) {
                $clean[(int) $ptID] = $handle;
            }
        }
        $this->config->save(self::CONFIG_KEY, $clean);
        $this->config->save(self::CONFIG_KEY_ON_PLACEMENT, array_values(array_intersect(array_map('intval', $onPlacement), array_keys($clean))));
    }

    /**
     * @return ProductType[]
     */
    public function getProductTypes(): array
    {
        return $this->em->getRepository(ProductType::class)->findBy([], ['ptName' => 'ASC']);
    }

    /**
     * The status the order's items reach in its current payment state, or null when at least one item needs manual
     * fulfilment or waits for the payment (or the order has no items).
     */
    public function statusFor(Order $order): ?string
    {
        $rules = $this->getRules();
        $onPlacement = $order->getPaid() ? null : array_flip($this->getOnPlacement());
        $handles = [];
        foreach ($order->getOrderItems() as $item) {
            $product = $item->getProductObject();
            $type = $product ? $product->getType() : null;
            $key = $type ? (int) $type->getTypeID() : self::NO_TYPE;
            if (!isset($rules[$key]) || ($onPlacement !== null && !isset($onPlacement[$key]))) {
                return null;
            }
            $handles[$rules[$key]] = true;
        }
        if (!$handles) {
            return null;
        }
        foreach (array_keys(OrderStatus::getList()) as $handle) {
            if (isset($handles[$handle])) {
                return $handle;
            }
        }

        return null;
    }

    /**
     * Whether apply() would change the order: not cancelled or refunded, still at the starting status, a rule that
     * applies for every item.
     */
    public function appliesTo(Order $order): bool
    {
        $starting = OrderStatus::getStartingStatus();

        return !$order->getCancelled() && !$order->getRefunded() && $starting
            && $order->getStatusHandle() === $starting->getHandle()
            && $this->statusFor($order) !== null;
    }

    public function apply(Order $order): bool
    {
        if (!$this->appliesTo($order)) {
            return false;
        }
        $this->recordStatus($order, $this->statusFor($order), $order->getPaid()
            ? t('Set automatically after payment: no item needs manual fulfilment.')
            : t('Set automatically when the order was placed: no item needs manual fulfilment.'));

        return true;
    }

    /**
     * Same as Order::updateStatus(), minus a store bug: OrderStatusHistory::getForOrder() sorts by date only, so a
     * second status change within the same second (order created and paid in one request: POS, invoice, editor) is
     * not seen as the current one and updateOrderStatusHistory() → Order::updateStatus() keeps writing rows until the
     * clock moves on. The entry is therefore dated at least one second after the previous one. Upstream fix: sort
     * getForOrder() by "oshDate DESC, oshID DESC".
     */
    private function recordStatus(Order $order, string $handle, string $comment): void
    {
        $previous = $order->getStatusHandle();
        $date = new \DateTime(date('Y-m-d H:i:s')); // whole seconds, like the column
        $last = $this->em->getConnection()->fetchOne('SELECT MAX(oshDate) FROM CommunityStoreOrderStatusHistories WHERE oID = ?', [$order->getOrderID()]);
        if ($last && new \DateTime($last) >= $date) {
            $date = (new \DateTime($last))->modify('+1 second');
        }
        $entry = new OrderStatusHistory();
        $entry->setOrderStatusHandle($handle);
        $entry->setUserID((int) $this->app->make(User::class)->getUserID());
        $entry->setDate($date);
        $entry->setOrder($order);
        $entry->setOrderStatusComment($comment);
        $entry->save();
        $this->app->make('director')->dispatch(OrderEvent::ORDER_STATUS_UPDATE, new OrderEvent($order, $previous));
    }

    /**
     * IDs of existing orders apply() would change (for the one-off migration of older orders), paid or not.
     *
     * @return int[]
     */
    public function pendingOrderIDs(): array
    {
        $starting = OrderStatus::getStartingStatus();
        if (!$starting) {
            return [];
        }
        $db = $this->em->getConnection();
        $ids = $db->fetchFirstColumn(
            'SELECT o.oID FROM CommunityStoreOrders o
             WHERE o.oCancelled IS NULL AND o.oRefunded IS NULL
               AND (SELECT h.oshStatus FROM CommunityStoreOrderStatusHistories h WHERE h.oID = o.oID ORDER BY h.oshDate DESC, h.oshID DESC LIMIT 1) = ?
             ORDER BY o.oID',
            [$starting->getHandle()]);

        return array_values(array_filter(array_map('intval', $ids), function (int $oID) {
            $order = Order::getByID($oID);

            return $order && $this->appliesTo($order);
        }));
    }

    /**
     * @return int number of orders moved on
     */
    public function applyToExisting(): int
    {
        $done = 0;
        foreach ($this->pendingOrderIDs() as $oID) {
            $order = Order::getByID($oID);
            if ($order && $this->apply($order)) {
                ++$done;
            }
        }

        return $done;
    }
}
