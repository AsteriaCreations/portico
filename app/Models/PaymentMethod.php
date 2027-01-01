<?php

namespace App\Models;

use Database\Factories\PaymentMethodFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

#[Fillable(['label', 'icon', 'code', 'requires_register_shift', 'one_time_only', 'available_at_desk', 'transaction_fee', 'sort_order', 'active'])]
class PaymentMethod extends Model
{
    /** @use HasFactory<PaymentMethodFactory> */
    use HasFactory;

    /**
     * What a kiosk check-in records (App\Services\KioskCheckInService).
     * The row is seeded inactive and off the desk, so nobody picks it.
     */
    public const KIOSK = 'kiosk';

    /**
     * What a check-in records when voucher credit covers the whole visit
     * (App\Services\CheckInService). Seeded inactive and off the desk too.
     */
    public const VOUCHER = 'voucher';

    /**
     * The icons a method can show beside what someone paid (the desk's
     * Checked in tonight list), as Heroicon names. A short list on purpose:
     * shapes staff can tell apart at a glance, no brand logos.
     */
    public const ICONS = [
        'banknotes', 'device-phone-mobile', 'credit-card', 'globe-alt', 'building-library',
        'wallet', 'gift', 'qr-code', 'currency-dollar', 'envelope', 'ellipsis-horizontal-circle',
    ];

    private const CASH_CODES_INSTANCE = 'payment-methods.cash-codes';

    /**
     * ICONS with a plain name each, for the Payment Methods picker.
     *
     * @return array<string, string>
     */
    public static function iconOptions(): array
    {
        $names = [
            'banknotes' => __('Banknotes'),
            'device-phone-mobile' => __('Phone'),
            'credit-card' => __('Card'),
            'globe-alt' => __('Globe'),
            'building-library' => __('Bank'),
            'wallet' => __('Wallet'),
            'gift' => __('Gift'),
            'qr-code' => __('QR code'),
            'currency-dollar' => __('Dollar sign'),
            'envelope' => __('Envelope'),
            'ellipsis-horizontal-circle' => __('Other'),
        ];

        return array_intersect_key($names, array_flip(self::ICONS));
    }

    public $timestamps = false;

    protected static function booted(): void
    {
        static::saved(fn () => static::forgetCashCodes());
        static::deleted(fn () => static::forgetCashCodes());
    }

    protected function casts(): array
    {
        return [
            'requires_register_shift' => 'boolean',
            'one_time_only' => 'boolean',
            'available_at_desk' => 'boolean',
            'transaction_fee' => 'decimal:2',
            'sort_order' => 'integer',
            'active' => 'boolean',
        ];
    }

    /**
     * @return array<string, string> code => label, for Select options.
     */
    public static function options(): array
    {
        return static::query()
            ->where('active', true)
            ->orderBy('sort_order')
            ->pluck('label', 'code')
            ->all();
    }

    /**
     * The subset of options() the Check-In Desk's payment pickers offer
     * (check-in, subscription sale, day pass): active methods with
     * available_at_desk on. "Record other payment" and the Manager+ edit
     * forms keep using options().
     *
     * @return array<string, string> code => label, for Select options.
     */
    public static function deskOptions(): array
    {
        return static::query()
            ->where('active', true)
            ->where('available_at_desk', true)
            ->orderBy('sort_order')
            ->pluck('label', 'code')
            ->all();
    }

    /**
     * The codes that require an open register shift to select, and that
     * count toward RegisterShiftService::cashReceived()'s box reconciliation.
     *
     * Read once per request and held in the service container, the same way
     * as MembershipSetting::current(): the desk's register box summary asked
     * for it five times on every 10s poll. Saving or deleting a method drops
     * the copy.
     *
     * @return Collection<int, string>
     */
    public static function cashCodes(): Collection
    {
        if (! app()->bound(self::CASH_CODES_INSTANCE)) {
            app()->instance(self::CASH_CODES_INSTANCE, static::query()
                ->where('requires_register_shift', true)
                ->pluck('code'));
        }

        return app(self::CASH_CODES_INSTANCE);
    }

    public static function forgetCashCodes(): void
    {
        app()->forgetInstance(self::CASH_CODES_INSTANCE);
    }

    /**
     * The desk methods someone can pay with to get cash out of the box
     * (RegisterShiftService::recordCashExchange()): deskOptions() without
     * the cash methods themselves or the seeded Comp, which moves no money.
     *
     * @return array<string, string> code => label, for Select options.
     */
    public static function cashExchangeOptions(): array
    {
        return collect(static::deskOptions())
            ->except([...static::cashCodes()->all(), 'comp'])
            ->all();
    }

    /**
     * The codes for methods a member may select only once, ever — using one
     * appends a dated note to their hospitality_note and disables all such
     * methods for them thereafter (Member::hasUsedOneTimeMethod()). E.g.
     * Venmo, PayPal.
     *
     * @return Collection<int, string>
     */
    public static function oneTimeCodes(): Collection
    {
        return static::query()
            ->where('one_time_only', true)
            ->pluck('code');
    }

    /**
     * The flat per-transaction surcharge configured for a method (0 for no
     * code, an unknown code, or a method with none set) — e.g. $2 for
     * Venmo/PayPal/electronic, modelling the real processor cost of
     * accepting that method. Folded straight into amount_paid by the
     * caller; this method never touches the database beyond the lookup.
     */
    /**
     * The desk's own methods only, and cash only with an open box -- the
     * same rule as the desk's payment pickers, re-checked by every service
     * that takes money at the desk (PrivateRentalService, AuctionService) so
     * a forged method or a cash payment with no box stops.
     */
    public static function assertDeskPayment(string $code, ?RegisterShift $shift): void
    {
        abort_unless(array_key_exists($code, static::deskOptions()), 422);
        abort_if($shift === null && static::cashCodes()->contains($code), 422, 'Cash needs an open box.');
        abort_if($shift !== null && $shift->closed_at !== null, 422, 'That box is closed.');
    }

    public static function feeFor(?string $code): float
    {
        if (! $code) {
            return 0.0;
        }

        return (float) (static::where('code', $code)->value('transaction_fee') ?? 0);
    }

    /**
     * A short note for staff (e.g. "A $2.00 transaction fee will be added
     * to the total.") shown live next to a payment_method Select so the fee
     * is visible before the total is charged, not just baked silently into
     * the recorded amount. Null when the method carries no fee.
     */
    public static function feeHelperText(?string $code): ?string
    {
        $fee = static::feeFor($code);

        return $fee > 0 ? __('A :amount transaction fee will be added to the total.', ['amount' => MembershipSetting::formatMoney($fee)]) : null;
    }
}
