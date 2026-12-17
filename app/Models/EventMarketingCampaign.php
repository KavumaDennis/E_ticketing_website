<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventMarketingCampaign extends Model
{
    public const CLEARING_AFTER_24H = 'after_24h';
    public const CLEARING_AFTER_EVENT = 'after_event';

    public const REWARD_FREE_REGULAR = 'free_regular_ticket';
    public const REWARD_FREE_VIP = 'free_vip_ticket';

    protected $fillable = [
        'event_id',
        'is_enabled',
        'squads_enabled',
        'commission_percent',
        'commission_fixed_ugx',
        'token_bonus_per_sale',
        'milestone_sales_target',
        'milestone_reward_type',
        'max_promoter_budget_ugx',
        'total_commission_spent_ugx',
        'clearing_policy',
        'squad_perk_tokens',
        'squad_min_size',
        'squad_organizer_perk_label',
    ];

    protected $casts = [
        'is_enabled' => 'boolean',
        'squads_enabled' => 'boolean',
        'commission_percent' => 'float',
        'commission_fixed_ugx' => 'float',
        'token_bonus_per_sale' => 'integer',
        'milestone_sales_target' => 'integer',
        'max_promoter_budget_ugx' => 'float',
        'total_commission_spent_ugx' => 'float',
        'squad_perk_tokens' => 'integer',
        'squad_min_size' => 'integer',
    ];

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function remainingBudget(): ?float
    {
        if ($this->max_promoter_budget_ugx === null) {
            return null;
        }

        return max(0.0, round((float) $this->max_promoter_budget_ugx - (float) $this->total_commission_spent_ugx, 2));
    }

    /**
     * Progressive tier schedule (funded 100% from organizer ticket proceeds, 0% from platform fee).
     * Promoters start modest and unlock higher rates as they convert more tickets for the event.
     *
     * @return array<int, array{tier: int, label: string, max_ticket: ?int, multiplier: float}>
     */
    public static function progressiveTiers(): array
    {
        return [
            ['tier' => 1, 'label' => 'Starter', 'max_ticket' => 3, 'multiplier' => 0.30],
            ['tier' => 2, 'label' => 'Rising', 'max_ticket' => 10, 'multiplier' => 0.50],
            ['tier' => 3, 'label' => 'Insider', 'max_ticket' => 25, 'multiplier' => 0.75],
            ['tier' => 4, 'label' => 'Top Promoter', 'max_ticket' => null, 'multiplier' => 1.00],
        ];
    }

    /**
     * Resolve the tier multiplier for a specific 1-based ticket index (e.g. 1st ticket = 0.30).
     */
    public static function tierForTicketIndex(int $ticketIndex): array
    {
        $idx = max(1, $ticketIndex);
        foreach (self::progressiveTiers() as $row) {
            if ($row['max_ticket'] === null || $idx <= $row['max_ticket']) {
                return $row;
            }
        }

        return self::progressiveTiers()[3];
    }

    /**
     * Describe a promoter's current progressive earning state given how many tickets they have
     * already converted for this event.
     *
     * @return array{
     *   tier_number: int,
     *   tier_label: string,
     *   current_effective_percent: float,
     *   max_commission_percent: float,
     *   next_tier_at: ?int,
     *   next_tier_percent: ?float,
     *   tickets_to_next_tier: int
     * }
     */
    public function progressiveTierStatus(int $convertedTickets): array
    {
        $maxPercent = round(min(35.0, max(0.0, (float) $this->commission_percent)), 2);
        $nextTicketIndex = max(1, $convertedTickets + 1);
        $current = self::tierForTicketIndex($nextTicketIndex);
        $tiers = self::progressiveTiers();

        $nextTier = null;
        foreach ($tiers as $t) {
            if ($t['tier'] === $current['tier'] + 1) {
                $nextTier = $t;
                break;
            }
        }

        $nextTierAt = $current['max_ticket'] !== null ? $current['max_ticket'] + 1 : null;
        $ticketsToNext = $nextTierAt !== null ? max(0, $nextTierAt - $convertedTickets) : 0;

        return [
            'tier_number' => (int) $current['tier'],
            'tier_label' => (string) $current['label'],
            'current_effective_percent' => round($maxPercent * (float) $current['multiplier'], 2),
            'max_commission_percent' => $maxPercent,
            'next_tier_at' => $nextTierAt,
            'next_tier_percent' => $nextTier ? round($maxPercent * (float) $nextTier['multiplier'], 2) : null,
            'tickets_to_next_tier' => $ticketsToNext,
        ];
    }

    /**
     * Calculate marginal progressive commission across $quantity tickets, starting after
     * $priorConvertedTickets already confirmed for this promoter on this event.
     *
     * Guarantees:
     * - Computed strictly on organizer's net ticket face value ($baseTotal, excluding platform service_fee).
     * - Never exceeds organizer's max commission_percent or remaining max_promoter_budget_ugx.
     */
    public function calculateProgressiveCommission(
        float $baseTotal,
        int $quantity = 1,
        int $priorConvertedTickets = 0
    ): float {
        if (! $this->is_enabled || $baseTotal <= 0) {
            return 0.0;
        }

        $qty = max(1, $quantity);
        $prior = max(0, $priorConvertedTickets);
        $capPercent = min(35.0, max(0.0, (float) $this->commission_percent));
        $unitPrice = $baseTotal / $qty;
        $fixedPerTicket = $this->commission_fixed_ugx !== null && (float) $this->commission_fixed_ugx > 0
            ? (float) $this->commission_fixed_ugx
            : null;

        $raw = 0.0;
        for ($i = 1; $i <= $qty; $i++) {
            $tier = self::tierForTicketIndex($prior + $i);
            $mult = (float) $tier['multiplier'];
            if ($fixedPerTicket !== null) {
                $raw += floor($fixedPerTicket * $mult);
            } else {
                $raw += floor($unitPrice * ($capPercent / 100) * $mult);
            }
        }

        // Hard safety ceilings: never exceed organizer's net ticket share or remaining budget.
        $maxAllowed = $fixedPerTicket !== null
            ? min($baseTotal, $fixedPerTicket * $qty)
            : round($baseTotal * ($capPercent / 100), 2);
        $raw = min($raw, $maxAllowed, $baseTotal);

        $remaining = $this->remainingBudget();
        if ($remaining !== null) {
            $raw = min($raw, $remaining);
        }

        return max(0.0, round($raw, 2));
    }

    public function calculateCommission(float $baseTotal, int $quantity = 1, int $priorConvertedTickets = 0): float
    {
        return $this->calculateProgressiveCommission($baseTotal, $quantity, $priorConvertedTickets);
    }
}
