<?php

namespace Dcodegroup\XeroIntegration;

use Dcodegroup\XeroIntegration\Enums\XeroRelationshipsEnum;
use Dcodegroup\XeroIntegration\Exceptions\XeroConfigException;
use Dcodegroup\XeroIntegration\Exceptions\XeroIntegrationException;
use Dcodegroup\XeroIntegration\Facades\XeroIntegrationService;
use Dcodegroup\XeroIntegration\Models\XeroToken;
use GuzzleHttp\Client;
use Illuminate\Support\Str;
use League\OAuth2\Client\Token\AccessToken;
use Override;
use XeroPHP\Application;

/**
 * @method XeroIntegration account()
 * @method XeroIntegration address()
 * @method XeroIntegration contact()
 * @method XeroIntegration contactPerson()
 * @method XeroIntegration trackingCategory()
 * @method XeroIntegration creditNote()
 * @method XeroIntegration invoice()
 * @method XeroIntegration item()
 * @method XeroIntegration itemPurchaseOrSale()
 * @method XeroIntegration lineItem()
 * @method XeroIntegration overpayment()
 * @method XeroIntegration payment()
 * @method XeroIntegration phone()
 * @method XeroIntegration prepayment()
 * @method XeroIntegration purchaseOrder()
 * @method XeroIntegration quote()
 * @method XeroIntegration employee_au()
 * @method XeroIntegration timesheet_au()
 * @method XeroIntegration timesheet_line_au()
 * @method XeroIntegration leave_application_au()
 * @method XeroIntegration leave_period_au()
 * @method XeroIntegration taxRate()
 * @method XeroIntegration earnings_rate_au()
 * @method XeroIntegration payroll_calendar_au()
 * @method XeroIntegration pay_run_au()
 * @method XeroIntegration payslip_au()
 */
class XeroApp extends Application
{
    protected XeroToken $tokenModel;

    protected AccessToken $oauthToken;

    public function __construct()
    {
        $tokenModel = $this->getTokenModel();
        $oauthToken = $this->getOauthToken($tokenModel);

        $this->tokenModel = $tokenModel;
        $this->oauthToken = $oauthToken;

        if (empty(config('xero-integration.webhooks.secret'))) {
            report(new XeroConfigException('Xero webhook secret is not configured. Please set the XERO_WEBHOOK_SECRET environment variable.'));
        }

        parent::__construct($oauthToken, $tokenModel->current_tenant_id);

        $this->config['webhook'] = [
            'signing_key' => config('xero-integration.webhooks.secret'),
        ];
    }

    public function refreshAfterUnauthorized(): void
    {
        $this->oauthToken = XeroIntegrationService::getToken(
            $this->tokenModel,
            true,
            $this->oauthToken->getToken(),
        );

        $this->setTransport(new Client([
            'headers' => [
                'Authorization' => sprintf('Bearer %s', $this->oauthToken->getToken()),
                'Xero-tenant-id' => $this->tokenModel->fresh()->current_tenant_id,
            ],
        ]));
    }

    public function __call(string $name, ?array $arguments)
    {
        $relationship = $this->findRelationship($name);

        if (empty($relationship)) {
            throw new XeroIntegrationException("Model '{$name}' not found in Xero integration.");
        }

        return new XeroIntegration($this, $this->load($relationship->getModelClass()));
    }

    public function __get(string $name)
    {
        $relationship = $this->findRelationship($name);

        if (empty($relationship)) {
            return null;
        }

        return $this->{$relationship->value}()->get();
    }

    public function getModelForRelationship(string $relationship): string
    {
        $enum = $this->findRelationship($relationship);

        if (empty($enum)) {
            throw new XeroIntegrationException("Relationship '{$relationship}' not found in Xero integration.");
        }

        return $enum->getModelClass();
    }

    protected function findRelationship(string $name): ?XeroRelationshipsEnum
    {
        $normalized = Str::camel(Str::singular($name));

        return XeroRelationshipsEnum::tryFrom($name) ?? XeroRelationshipsEnum::tryFrom($normalized);
    }

    /**
     * @param  string  $model
     * @return XeroQuery
     */
    #[Override]
    public function load($model)
    {
        $query = new XeroQuery($this);

        return $query->from($model);
    }

    protected function getTokenModel()
    {
        $tokenModel = XeroIntegrationService::getTokenModel();

        if (empty($tokenModel)) {
            throw new XeroIntegrationException('No Xero token found in the database. Please connect your Xero account.');
        }

        return $tokenModel;
    }

    protected function getOauthToken(?XeroToken $tokenModel = null)
    {
        $oauthToken = XeroIntegrationService::getToken($tokenModel);

        if (empty($oauthToken)) {
            throw new XeroIntegrationException('Unable to retrieve a valid OAuth token for Xero integration.');
        }

        return $oauthToken;
    }
}
