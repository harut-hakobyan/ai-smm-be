<?php
declare(strict_types=1);
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class Tenant extends Model
{
    protected $fillable = ['name', 'slug', 'status', 'timezone'];

    public function getRouteKeyName(): string { return 'slug'; }
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('role')->withTimestamps();
    }
    public function businessProfile(): HasOne { return $this->hasOne(BusinessProfile::class); }
    public function businessKnowledgeItems(): HasMany { return $this->hasMany(BusinessKnowledgeItem::class); }
    public function settings(): HasOne { return $this->hasOne(TenantSetting::class); }
    public function socialConnections(): HasMany { return $this->hasMany(SocialConnection::class); }
    public function learningPatterns(): HasMany { return $this->hasMany(SocialLearningPattern::class); }
    public function directorSessions(): HasMany { return $this->hasMany(SmmDirectorSession::class); }
    public function directorRuns(): HasMany { return $this->hasMany(SmmDirectorRun::class); }
    public function contentGenerationRuns(): HasMany { return $this->hasMany(SocialContentGenerationRun::class); }
    public function contentDrafts(): HasMany { return $this->hasMany(SocialContentDraft::class); }
    public function campaignPlans(): HasMany { return $this->hasMany(SocialCampaignPlan::class); }
    public function campaignPlanRuns(): HasMany { return $this->hasMany(SocialCampaignPlanRun::class); }
    public function calendarPlans(): HasMany { return $this->hasMany(SocialContentCalendarPlan::class); }
    public function visualGenerationRuns(): HasMany { return $this->hasMany(SocialVisualGenerationRun::class); }
    public function visualAssets(): HasMany { return $this->hasMany(SocialVisualAsset::class); }
    public function approvalEvents(): HasMany { return $this->hasMany(SocialContentApprovalEvent::class); }
    public function publications(): HasMany { return $this->hasMany(SocialPublication::class); }
    public function salesOrders(): HasMany { return $this->hasMany(SocialSalesOrder::class); }
    public function salesOrderAttributions(): HasMany { return $this->hasMany(SocialSalesOrderAttribution::class); }
    public function inboundEvents(): HasMany { return $this->hasMany(SocialInboundEvent::class); }
    public function conversationSignals(): HasMany { return $this->hasMany(SocialConversationSignal::class); }
    public function replyDrafts(): HasMany { return $this->hasMany(SocialReplyDraft::class); }
    public function replySends(): HasMany { return $this->hasMany(SocialReplySend::class); }
    public function agentDecisions(): HasMany { return $this->hasMany(SocialAgentDecision::class); }
    public function autopilotRuns(): HasMany { return $this->hasMany(SocialAutopilotRun::class); }
    public function experiments(): HasMany { return $this->hasMany(SocialExperiment::class); }
    public function trendSignals(): HasMany { return $this->hasMany(SocialTrendSignal::class); }
    public function sourceAssets(): HasMany { return $this->hasMany(SocialSourceAsset::class); }
}
