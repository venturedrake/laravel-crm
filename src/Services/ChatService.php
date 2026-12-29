<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Mail\ChatRequestInitiated;
use VentureDrake\LaravelCrm\Mail\MissedChatNotification;
use VentureDrake\LaravelCrm\Models\ChatConversation;
use VentureDrake\LaravelCrm\Models\ChatMessage;
use VentureDrake\LaravelCrm\Models\ChatVisitor;
use VentureDrake\LaravelCrm\Models\ChatVisitorPageView;
use VentureDrake\LaravelCrm\Models\ChatWidget;
use VentureDrake\LaravelCrm\Notifications\Concerns\ResolvesFeatureRecipients;
use VentureDrake\LaravelCrm\Repositories\ChatRepository;

class ChatService
{
    use ResolvesFeatureRecipients;

    private ChatRepository $repository;

    public function __construct(ChatRepository $repository)
    {
        $this->repository = $repository;
    }

    /**
     * Find or create the visitor record for a widget + visitor token.
     */
    public function findOrCreateVisitor(ChatWidget $widget, ?string $visitorToken, array $context = []): ChatVisitor
    {
        $visitor = $visitorToken
            ? ChatVisitor::where('chat_widget_id', $widget->id)->where('visitor_token', $visitorToken)->first()
            : null;

        if (! $visitor) {
            $visitor = ChatVisitor::create([
                'chat_widget_id' => $widget->id,
                'team_id' => $widget->team_id,
                'ip_address' => $context['ip'] ?? null,
                'user_agent' => $context['user_agent'] ?? null,
                'current_url' => $context['current_url'] ?? null,
            ]);
        }

        $visitor->forceFill([
            'last_seen_at' => now(),
            'current_url' => $context['current_url'] ?? $visitor->current_url,
        ])->save();

        return $visitor;
    }

    /**
     * Find the visitor's latest non-closed conversation, if any.
     *
     * Read-only — does NOT create a new conversation. Used by endpoints
     * that should only act on an already-started conversation (e.g. init/poll).
     */
    public function findOpenConversationForVisitor(ChatVisitor $visitor): ?ChatConversation
    {
        return $visitor->conversations()
            ->where('status', '!=', 'closed')
            ->latest()
            ->first();
    }

    /**
     * Get or open a conversation for the visitor. Creates one if none exists.
     *
     * Should only be called once the visitor has explicitly initiated a chat
     * (e.g. submitted the "Start chat" identity form).
     */
    public function openConversationForVisitor(ChatVisitor $visitor): ChatConversation
    {
        $conversation = $this->findOpenConversationForVisitor($visitor);

        if (! $conversation) {
            $conversation = ChatConversation::create([
                'chat_widget_id' => $visitor->chat_widget_id,
                'chat_visitor_id' => $visitor->id,
                'team_id' => $visitor->team_id,
                'status' => 'open',
            ]);
        }

        return $conversation;
    }

    public function sendVisitorMessage(ChatConversation $conversation, string $body): ChatMessage
    {
        return ChatMessage::create([
            'chat_conversation_id' => $conversation->id,
            'team_id' => $conversation->team_id,
            'sender_type' => 'visitor',
            'sender_id' => $conversation->chat_visitor_id,
            'body' => $body,
        ]);
    }

    public function sendAgentMessage(ChatConversation $conversation, int $userId, string $body): ChatMessage
    {
        $message = ChatMessage::create([
            'chat_conversation_id' => $conversation->id,
            'team_id' => $conversation->team_id,
            'sender_type' => 'user',
            'sender_id' => $userId,
            'body' => $body,
        ]);

        if (! $conversation->user_assigned_id) {
            $conversation->update(['user_assigned_id' => $userId]);
        }

        return $message;
    }

    public function markRead(ChatConversation $conversation, string $forSender = 'visitor'): void
    {
        $conversation->messages()
            ->where('sender_type', $forSender)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }

    /**
     * Mark all agent messages in the conversation as read by the visitor.
     */
    public function markReadByVisitor(ChatConversation $conversation): void
    {
        static $hasColumn = null;
        if ($hasColumn === null) {
            $hasColumn = Schema::hasColumn(config('laravel-crm.db_table_prefix').'chat_messages', 'visitor_read_at');
        }
        if (! $hasColumn) {
            return;
        }

        $conversation->messages()
            ->where('sender_type', 'user')
            ->whereNull('visitor_read_at')
            ->update(['visitor_read_at' => now()]);
    }

    /**
     * Count agent messages the visitor has NOT yet read.
     */
    public function unreadForVisitor(ChatConversation $conversation): int
    {
        static $hasColumn = null;
        if ($hasColumn === null) {
            $hasColumn = Schema::hasColumn(config('laravel-crm.db_table_prefix').'chat_messages', 'visitor_read_at');
        }
        if (! $hasColumn) {
            return 0;
        }

        return $conversation->messages()
            ->where('sender_type', 'user')
            ->whereNull('visitor_read_at')
            ->count();
    }

    public function close(ChatConversation $conversation): void
    {
        $conversation->update([
            'status' => 'closed',
            'closed_at' => now(),
        ]);
    }

    /**
     * Count CRM agents who were active in the last 15 minutes.
     * Uses the `last_online_at` column updated by LastOnlineAt middleware.
     */
    public function agentsOnlineCount(): int
    {
        try {
            return DB::table('users')
                ->where('crm_access', 1)
                ->where('last_online_at', '>=', now()->subMinutes(15))
                ->count();
        } catch (\Exception $e) {
            return 0;
        }
    }

    /**
     * Append an automated offline system message to the conversation.
     * Only creates one per conversation to avoid spamming the visitor.
     */
    public function sendOfflineAutoReply(ChatConversation $conversation): ?ChatMessage
    {
        $alreadySent = $conversation->messages()
            ->where('sender_type', 'system')
            ->exists();

        if ($alreadySent) {
            return null;
        }

        return ChatMessage::create([
            'chat_conversation_id' => $conversation->id,
            'team_id' => $conversation->team_id,
            'sender_type' => 'system',
            'sender_id' => null,
            'body' => trans('laravel-crm::lang.chat_offline_auto_reply'),
        ]);
    }

    /**
     * Email all Owner-role CRM users when a visitor (who has provided their
     * name/email) sends their first message in a conversation.
     * Only fires once per conversation.
     */
    public function notifyOwnersChatRequest(ChatConversation $conversation, ChatMessage $message): void
    {
        try {
            foreach ($this->ownersFor($conversation) as $owner) {
                Mail::to($owner)->send(
                    new ChatRequestInitiated($conversation, $conversation->visitor, $message)
                );
            }
        } catch (\Exception $e) {
            Log::warning('[laravel-crm] Chat request initiated notification failed: '.$e->getMessage());
        }
    }

    /**
     * Email all Owner-role CRM users about a missed chat message.
     * Fires once per conversation (guarded by sendOfflineAutoReply check).
     */
    public function notifyOwnersMissedChat(ChatConversation $conversation, ChatMessage $message): void
    {
        try {
            foreach ($this->ownersFor($conversation) as $owner) {
                Mail::to($owner)->send(
                    new MissedChatNotification($conversation, $conversation->visitor, $message)
                );
            }
        } catch (\Exception $e) {
            Log::warning('[laravel-crm] Missed chat notification failed: '.$e->getMessage());
        }
    }

    /**
     * The Owners of the team a conversation belongs to, or every Owner with
     * teams off. All teams share one Owner role, so the role alone would send a
     * visitor's message to every tenant.
     */
    protected function ownersFor(ChatConversation $conversation): Collection
    {
        return $this->ownerRoleUsers($conversation->team_id)->where('crm_access', 1);
    }

    /**
     * Record a page view for the visitor. De-dupes against the latest entry —
     * we don't insert if the URL matches the most recent view.
     */
    public function recordPageView(ChatVisitor $visitor, ?string $url, ?string $title = null): ?ChatVisitorPageView
    {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }

        // Cap field lengths defensively
        $url = mb_substr($url, 0, 2048);
        $title = $title !== null ? mb_substr(trim($title), 0, 512) : null;

        // Skip silently if the page-views table hasn't been migrated yet on the host.
        if (! Schema::hasTable(config('laravel-crm.db_table_prefix').'chat_visitor_page_views')) {
            return null;
        }

        $latest = $visitor->pageViews()->first();
        if ($latest && $latest->url === $url) {
            // Same page — just bump viewed_at so "current page" stays accurate
            $latest->update(['viewed_at' => now()]);

            return $latest;
        }

        return ChatVisitorPageView::create([
            'chat_visitor_id' => $visitor->id,
            'team_id' => $visitor->team_id,
            'url' => $url,
            'title' => $title,
            'viewed_at' => now(),
        ]);
    }
}
