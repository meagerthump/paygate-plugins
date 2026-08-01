<?php

namespace Paygate\Crypto;

use XF\AddOn\AbstractSetup;
use XF\AddOn\StepRunnerInstallTrait;
use XF\AddOn\StepRunnerUninstallTrait;
use XF\AddOn\StepRunnerUpgradeTrait;

class Setup extends AbstractSetup
{
    use StepRunnerInstallTrait;
    use StepRunnerUpgradeTrait;
    use StepRunnerUninstallTrait;

    public function installStep1(): void
    {
        $this->db()->insert(
            'xf_payment_provider',
            [
                'provider_id' => 'paygateCrypto',
                'provider_class' => 'Paygate\\Crypto:PaygateProvider',
                'addon_id' => 'Paygate/Crypto'
            ],
            false,
            'addon_id = VALUES(addon_id)'
        );
    }

    public function uninstallStep1(): void
    {
        $this->db()->delete('xf_payment_provider', "provider_id = 'paygateCrypto'");
    }
}
