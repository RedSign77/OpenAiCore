<?php

/**
 * AiCore
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Proprietary License that is bundled
 * with this package in the file COPYING.txt.
 *
 * @category   Vendor
 * @package    WebtechSolutions_AiCore
 * @copyright  Copyright (c) 2026 Webtech Solutions
 * @license    Proprietary
 */

declare(strict_types=1);

namespace WebtechSolutions\AiCore\Controller\Adminhtml\Gateway;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use WebtechSolutions\AiCore\Api\GatewayClientInterface;
use WebtechSolutions\AiCore\Model\Gateway\Exception\GatewayException;

/**
 * "Test connection" button: calls GET /v1/status with the saved configuration.
 */
class Test extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'WebtechSolutions_AiCore::config';

    public function __construct(
        Context $context,
        private readonly JsonFactory $jsonFactory,
        private readonly GatewayClientInterface $gateway
    ) {
        parent::__construct($context);
    }

    public function execute(): Json
    {
        $result = $this->jsonFactory->create();

        try {
            $status = $this->gateway->status();
        } catch (GatewayException $e) {
            return $result->setData([
                'success' => false,
                'message' => (string)__('Connection failed: %1 (%2)', $e->getMessage(), $e->getErrorCode()),
            ]);
        }

        return $result->setData(['success' => true, 'message' => self::describe($status)]);
    }

    /**
     * @param array<string, mixed> $status
     */
    public static function describe(array $status): string
    {
        $plan = $status['subscription']['plan']['name'] ?? '-';
        $state = $status['subscription']['status'] ?? '-';
        $remaining = $status['quota']['remaining'] ?? '-';
        $monthly = $status['quota']['monthly_credits'] ?? '-';
        $tasks = implode(', ', (array)($status['tasks'] ?? []));

        return (string)__(
            "Connected.\nPlan: %1 (%2)\nCredits left this month: %3 of %4\nAvailable tasks: %5",
            $plan,
            $state,
            $remaining,
            $monthly,
            $tasks !== '' ? $tasks : '-'
        );
    }
}
