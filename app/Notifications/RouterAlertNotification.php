<?php

namespace App\Notifications;

use App\Models\Router;
use App\Notifications\Channels\FcmChannel;
use App\Notifications\Concerns\ThrottlesMail;
use App\Services\PlatformEmailSettingsService;
use App\Support\AudienceMessage;
use App\Support\NotificationEvents;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class RouterAlertNotification extends Notification implements ShouldQueue
{
    use Queueable, ThrottlesMail;

    public const TYPE_OFFLINE = 'offline';

    public const TYPE_ONLINE = 'online';

    public const TYPE_HIGH_CPU = 'high_cpu';

    public const TYPE_HIGH_RAM = 'high_ram';

    private const LABELS = [
        self::TYPE_OFFLINE => 'Router unreachable',
        self::TYPE_ONLINE => 'Router back online',
        self::TYPE_HIGH_CPU => 'High CPU usage',
        self::TYPE_HIGH_RAM => 'High RAM usage',
    ];

    public function __construct(
        public readonly Router $router,
        public readonly string $type,
        public readonly string $message,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        // 2026-12-18 (Phase 4): respects the user's "Router alerts"
        // preference, and also pushes to their phone when configured.
        if (! NotificationEvents::enabledFor($notifiable, NotificationEvents::ROUTER_ALERT)) {
            return [];
        }

        $channels = ['database', FcmChannel::class];

        // A super admin can switch a whole kind of router email off for everyone (2026-12-28).
        $kind = in_array($this->type, [self::TYPE_OFFLINE, self::TYPE_ONLINE], true)
            ? PlatformEmailSettingsService::ROUTER_STATUS
            : PlatformEmailSettingsService::ROUTER_LOAD;

        if (($notifiable->notify_by_email ?? true) && app(PlatformEmailSettingsService::class)->enabled($kind)) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $this->router->loadMissing('shop.tenant');

        return (new MailMessage)
            ->subject(__(':app alert: :label -- :router', ['app' => config('app.name'), 'label' => $this->label(), 'router' => $this->router->name]))
            ->greeting($this->label())
            ->line($this->messageFor($notifiable))
            ->line(__('Router: :router (:shop)', ['router' => $this->router->name, 'shop' => $this->router->shop?->name]))
            ->action(__('View router'), $this->routerUrl($notifiable));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'router_id' => $this->router->id,
            'router_name' => $this->router->name,
            'type' => $this->type,
            'event' => NotificationEvents::ROUTER_ALERT,
            'label' => $this->label(),
            'message' => $this->messageFor($notifiable),
            'url' => $this->routerUrl($notifiable),
        ];
    }

    /**
     * The router's detail page is super-admin-only, so everyone else is
     * sent to the Routers list instead of a 403 (2026-12-26).
     */
    private function routerUrl(object $notifiable): string
    {
        return method_exists($notifiable, 'isSuperAdmin') && $notifiable->isSuperAdmin()
            ? route('admin.routers.show', $this->router)
            : route('admin.routers.index');
    }

    /** @return array{title: string, body: string, data: array<string, string>} */
    public function toFcm(object $notifiable): array
    {
        return [
            'title' => $this->label(),
            'body' => $this->messageFor($notifiable),
            'data' => ['event' => NotificationEvents::ROUTER_ALERT, 'router_id' => (string) $this->router->id],
        ];
    }

    private function label(): string
    {
        return __(self::LABELS[$this->type] ?? 'Router alert');
    }

    /**
     * Super admins get the technical message (ping, CPU %); tenant admins
     * get plain words (2026-12-28).
     */
    public function messageFor(object $notifiable): string
    {
        $name = $this->router->name;
        $plain = match ($this->type) {
            self::TYPE_OFFLINE => __(':router has gone offline. Customers on it may not be able to connect.', ['router' => $name]),
            self::TYPE_ONLINE => __(':router is back online.', ['router' => $name]),
            default => __(':router is very busy right now, so customers may notice slower internet.', ['router' => $name]),
        };

        return AudienceMessage::for($notifiable, $this->message, $plain) ?? $plain;
    }
}
