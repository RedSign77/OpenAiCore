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

namespace WebtechSolutions\AiCore\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * The module talks to the Webtech Solutions gateway now: drop the old direct-OpenAI
 * settings, including the old API key (it is not a gateway key).
 */
class RemoveLegacyOpenAiConfig implements DataPatchInterface
{
    private const PATHS = [
        'aicore/general/organization_id',
        'aicore/general/model',
        'aicore/general/models_synced_at',
        'aicore/general/available_models',
        'aicore/general/api_endpoint',
        'aicore/general/api_key',
    ];

    public function __construct(private readonly ModuleDataSetupInterface $moduleDataSetup)
    {
    }

    public function apply(): self
    {
        $connection = $this->moduleDataSetup->getConnection();
        $connection->delete(
            $this->moduleDataSetup->getTable('core_config_data'),
            ['path IN (?)' => self::PATHS]
        );

        return $this;
    }

    public static function getDependencies(): array
    {
        return [];
    }

    public function getAliases(): array
    {
        return [];
    }
}
