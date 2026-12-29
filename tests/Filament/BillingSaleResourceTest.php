<?php

namespace AnilcanCakir\MagicStarter\Tests\Filament;

use AnilcanCakir\MagicStarter\Enums\BillingProvider;
use AnilcanCakir\MagicStarter\Enums\BillingSaleKind;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Filament\MagicStarterPlugin;
use AnilcanCakir\MagicStarter\Filament\Resources\BillingSales\BillingSaleResource;
use AnilcanCakir\MagicStarter\Filament\Resources\BillingSales\Pages\ListBillingSales;
use AnilcanCakir\MagicStarter\Models\BillingSale;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteAdminUser;
use Filament\Panel;
use Livewire\Livewire;

/**
 * The read-only list of the sales record, for the admins who may see billing and nobody else.
 */
class BillingSaleResourceTest extends FilamentTestCase
{
    private const BILLING_EMAIL = 'money@example.com';

    private const SUPPORT_EMAIL = 'support@example.com';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('magic-starter.features', [Features::billing(), Features::salesRecord()]);
        $app['config']->set('magic-starter.billing.tier_order', ['free', 'pro']);
        $app['config']->set('magic-starter.admin.emails', [self::BILLING_EMAIL, self::SUPPORT_EMAIL]);
        $app['config']->set('magic-starter.admin.billing_emails', [self::BILLING_EMAIL]);
    }

    public function test_it_is_mounted_only_with_the_sales_record(): void
    {
        config()->set('magic-starter.features', [Features::billing()]);
        $off = Panel::make()->id('sales-off')->plugin(MagicStarterPlugin::make());

        config()->set('magic-starter.features', [Features::billing(), Features::salesRecord()]);
        $on = Panel::make()->id('sales-on')->plugin(MagicStarterPlugin::make());

        $this->assertNotContains(BillingSaleResource::class, $off->getResources());
        $this->assertContains(BillingSaleResource::class, $on->getResources());
    }

    public function test_the_list_shows_the_record_and_offers_no_write_action(): void
    {
        $sale = $this->sale(['gross_minor' => 1250, 'currency' => 'EUR']);
        $trial = $this->sale(['record_key' => 'app_store:trial_started:2', 'kind' => BillingSaleKind::TRIAL_STARTED]);
        $refund = $this->sale(['record_key' => 'app_store:refund:1', 'kind' => BillingSaleKind::REFUND]);

        Livewire::actingAs($this->admin(self::BILLING_EMAIL))
            ->test(ListBillingSales::class)
            ->assertCanSeeTableRecords([$sale, $trial, $refund])
            ->assertSee('12.50 EUR')
            ->assertSee('User 42')
            ->assertActionDoesNotExist('create')
            ->assertTableActionDoesNotExist('edit')
            ->assertTableActionDoesNotExist('delete')
            ->filterTable('kind', BillingSaleKind::TRIAL_STARTED->value)
            ->assertCanSeeTableRecords([$trial])
            ->assertCanNotSeeTableRecords([$sale]);

        $this->assertSame(['index'], array_keys(BillingSaleResource::getPages()));
    }

    public function test_an_admin_who_may_not_see_billing_reaches_nothing(): void
    {
        $this->actingAs($this->admin(self::SUPPORT_EMAIL));

        $this->assertFalse(BillingSaleResource::canAccess());
        $this->get(BillingSaleResource::getUrl('index'))->assertForbidden();

        $this->actingAs($this->admin(self::BILLING_EMAIL));

        $this->assertTrue(BillingSaleResource::canAccess());
        $this->get(BillingSaleResource::getUrl('index'))->assertOk();
    }

    public function test_every_label_exists_in_every_shipped_locale(): void
    {
        foreach (['en', 'tr'] as $locale) {
            app()->setLocale($locale);

            $this->assertStringNotContainsString('admin_misc', BillingSaleResource::getNavigationLabel(), $locale);
            $this->assertStringNotContainsString('admin_misc', BillingSaleResource::getModelLabel(), $locale);
            $this->assertStringNotContainsString('admin_misc', BillingSaleResource::getPluralModelLabel(), $locale);
        }
    }

    private function admin(string $email): ConcreteAdminUser
    {
        return ConcreteAdminUser::query()->firstOrCreate(['email' => $email], [
            'name' => 'Ops',
            'password' => 'secret',
            'email_verified_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function sale(array $attributes = []): BillingSale
    {
        return BillingSale::query()->create([
            'record_key' => 'app_store:purchase:1',
            'billable_type' => 'App\\Models\\User',
            'billable_id' => '42',
            'provider' => BillingProvider::APP_STORE,
            'kind' => BillingSaleKind::FIRST_PURCHASE,
            'sandbox' => false,
            'occurred_at' => now(),
            'transaction_id' => '1',
            ...$attributes,
        ]);
    }
}
