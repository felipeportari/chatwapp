<?php

namespace App\Filament\App\Widgets\Concerns;

use App\Enums\ConversationEventType;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Conversations\ConversationVisibility;
use App\Support\ReportPeriod;
use Carbon\CarbonImmutable;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Report queries for the company dashboard. They always start from the
 * conversations visible to the user, through the tenant scope.
 */
trait ReportsOnConversations
{
    use InteractsWithPageFilters;

    protected function user(): User
    {
        /** @var User $user */
        $user = Auth::guard('web')->user();

        return $user;
    }

    protected function timezone(): string
    {
        return $this->user()->tenant->timezone;
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    protected function period(): array
    {
        return ReportPeriod::range($this->pageFilters['period'] ?? 'today', $this->timezone());
    }

    protected function periodLabel(): string
    {
        return ReportPeriod::label($this->pageFilters['period'] ?? 'today');
    }

    /**
     * @return Builder<Conversation>
     */
    protected function visibleConversations(): Builder
    {
        return app(ConversationVisibility::class)->scope(Conversation::query(), $this->user());
    }

    /**
     * Conversations opened by a customer (not started by an agent) in the
     * period that already got a human answer: the base for first response time.
     *
     * @return Builder<Conversation>
     */
    protected function answeredInPeriod(): Builder
    {
        [$from, $to] = $this->period();

        return $this->visibleConversations()
            ->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->whereNotNull('first_response_at')
            // Guards against clock skew between WhatsApp timestamps and ours.
            ->whereColumn('first_response_at', '>=', 'created_at')
            ->whereDoesntHave('events', fn (Builder $events) => $events->where('type', ConversationEventType::Started));
    }

    protected static function canViewManagerReports(): bool
    {
        $user = Auth::guard('web')->user();

        return $user instanceof User && ($user->isAdmin() || $user->isSupervisor());
    }
}
