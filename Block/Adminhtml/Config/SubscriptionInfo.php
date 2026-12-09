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

namespace WebtechSolutions\AiCore\Block\Adminhtml\Config;

use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

class SubscriptionInfo extends Field
{
    public const SUBSCRIPTIONS_URL = 'https://webtech-solutions.hu/account/subscriptions';

    protected function _getElementHtml(AbstractElement $element): string
    {
        return sprintf(
            '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
            $this->escapeUrl(self::SUBSCRIPTIONS_URL),
            $this->escapeHtml((string)__('Manage your subscription at webtech-solutions.hu'))
        );
    }
}
