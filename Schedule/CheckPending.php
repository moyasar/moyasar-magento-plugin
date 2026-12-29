<?php

namespace Moyasar\Magento2\Schedule;

use DateInterval;
use DateTime;
use Exception;
use Magento\Framework\App\Cache\Frontend\Pool;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\Collection;
use Moyasar\Magento2\Helper\MoyasarCoupon;
use Moyasar\Magento2\Helper\MoyasarHelper;
use Moyasar\Magento2\Helper\MoyasarLogs;
use Moyasar\Magento2\Model\Payment\MoyasarPayments;
use Moyasar\Magento2\Model\Payment\MoyasarPaymentsApplePay;
use Moyasar\Magento2\Model\Payment\MoyasarPaymentsSamsungPay;
use Moyasar\Magento2\Model\Payment\MoyasarPaymentsStcPay;
use Psr\Log\LoggerInterface;

class CheckPending
{
    private $orderCollection;
    private $orderRepo;
    private $moyasarHelper;
    private $cachePool;
    private $logger;

    protected $moyasarCoupon;

    public function __construct(
        Collection $orderCollection,
        OrderRepositoryInterface $orderRepo,
        MoyasarHelper $moyasarHelper,
        Pool $cachePool,
        LoggerInterface $logger,
        MoyasarCoupon $moyasarCoupon
    ) {
        $this->orderCollection = $orderCollection;
        $this->orderRepo = $orderRepo;
        $this->moyasarHelper = $moyasarHelper;
        $this->cachePool = $cachePool;
        $this->logger = new MoyasarLogs();;
        $this->moyasarCoupon = $moyasarCoupon;
    }

    public function cron(): void
    {
        if (!$this->moyasarHelper->isCronEnabled()) {
            return;
        }

        foreach ($this->pendingOrders() as $order) {
            if ($this->isChecked($order->getIncrementId())) {
                continue;
            }

            $this->logger->info('[CronJob] Checking pending order payments ' . $order->getIncrementId() . '...');

            try {
                $this->processPayment($order);
                $this->markChecked($order->getIncrementId());
            } catch (Exception $exception) {
                $this->logger->error($exception);
            }
        }
    }

    /**
     * @param Order $order
     * @return void
     */
    private function processPayment($order)
    {
        $order = $this->orderRepo->get($order->getId());

        $state = $order->getState();

        // Allow cancel of order
        $order->setState(Order::STATE_PAYMENT_REVIEW);

        $this->logger->info("[CronJob] Processing pending order " . $order->getIncrementId());

        $apiPayments = $this->moyasarHelper->getOrderPayments($order->getId());
        usort($apiPayments, function ($a, $b) {
            return new DateTime($a['created_at']) < new DateTime($b['created_at']) ? -1 : 1;
        });

        if (count($apiPayments) == 0) {
            $this->logger->info("[CronJob] No payments for order " . $order->getIncrementId() . ' trying canceling...');

            try {
                $order->registerCancellation('[CronJob] Order was canceled because there were no payment attempts within 15 minutes.', false);
            } catch (LocalizedException $e) {
                $order->addCommentToStatusHistory('[CronJob] Order cannot be canceled automatically, order must be canceled manually.');
            }

            $this->orderRepo->save($order);
            return;
        }

        foreach ($apiPayments as $payment) {
            $order->addCommentToStatusHistory(
                'Payment: ' .
                $payment['id'] .
                ', status: ' .
                $payment['status'] .
                ', message: ' .
                $payment['source']['message']
            );
        }

        $paidPayments = array_filter($apiPayments, function ($p) {
            return $p['status'] == 'paid';
        });

        // No successful payments, add all IDs in history and cancel order
        if (count($paidPayments) == 0) {
            $this->logger->info("Zero paid payments for order " . $order->getIncrementId() . ' trying canceling...');

            $order->getPayment()->setLastTransId($apiPayments[count($apiPayments) - 1]['id']);

            try {
                $order->registerCancellation('No successful payments, order canceled.', false);
            } catch (LocalizedException $e) {
                $order->addCommentToStatusHistory('Order cannot be canceled automatically, order must be canceled manually.');
            }

            $this->orderRepo->save($order);
            return;
        }

        $ownPayments = array_values(array_filter($paidPayments, function ($p) use ($order) {
            return count($this->moyasarHelper->checkPaymentOwnership($order, $p)) == 0;
        }));

        if (count($ownPayments) == 0) {
            $this->logger->warning("[CronJob] Paid payment does not match order " . $order->getIncrementId() . ', order needs manual review.');
            $order->setState($state)->hold();
            $order->addCommentToStatusHistory('[CronJob] A paid payment was found but it is not the one initiated for this order, please review it manually.');
            $this->orderRepo->save($order);
            return;
        }

        $payment = $ownPayments[0];

        $this->moyasarCoupon->tryApplyCouponToOrder($order, $payment);
        $errors = $this->moyasarHelper->checkPaymentForErrors($order, $payment);
        if (count($errors) > 0) {
            $this->logger->info("Order had errors " . $order->getIncrementId() . ' trying canceling...');

            array_unshift($errors, 'Un-matching payment details ' . $payment['id']);

            $order->registerCancellation(implode("\n", $errors));
            $order->getPayment()->setLastTransId($payment['id']);
            $order->addCommentToStatusHistory('Order was canceled automatically by cron jobs.');
            $this->orderRepo->save($order);

            return;
        }

        $this->moyasarHelper->processSuccessfulOrder($order, $payment);
        $this->logger->info("[CronJob] Processed order " . $order->getIncrementId());
    }

    /**
     * @return Order[]
     */
    private function pendingOrders(): array
    {
        $query = $this->orderCollection
            ->getSelect()
            ->join(['pp' => 'sales_order_payment'], 'main_table.entity_id = pp.parent_id')
            ->where('updated_at >= ?', $this->date()->sub(DateInterval::createFromDateString('360 hour'))->format('Y-m-d H:i:s'))
            ->where('updated_at <= ?', $this->date()->sub(DateInterval::createFromDateString('5 minutes'))->format('Y-m-d H:i:s'))
            ->where('main_table.state in (?)', ['new', 'pending_payment'])
            ->where('pp.method in (?)', [MoyasarPayments::CODE, MoyasarPaymentsApplePay::CODE, MoyasarPaymentsStcPay::CODE, MoyasarPaymentsSamsungPay::CODE]);

        return $this->orderCollection->load($query)->getItems();
    }

    private function cache()
    {
        return $this->cachePool->current();
    }

    private function cacheKey(string $id): string
    {
        return "moy_check_pending_order_$id";
    }

    private function isChecked(string $id): bool
    {
        return $this->cache()->load($this->cacheKey($id)) == 'true';
    }

    /**
     * @param string $id
     * @return void
     */
    private function markChecked(string $id): void
    {
        $this->cache()->save('true', $this->cacheKey($id), [], 60 * 30);
    }

    private function date()
    {
        return new DateTime('now');
    }
}
