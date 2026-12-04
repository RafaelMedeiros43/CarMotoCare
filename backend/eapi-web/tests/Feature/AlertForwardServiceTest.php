<?php

namespace Tests\Feature;

use App\Events\AlertCreated;
use App\Services\AlertForwardService;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Reencaminhamento de app/alert/created para o browser (docs/mqtt/mqtt-contract.md, secção 5, lado da EAPI):
 * validação A1/A2 e evento alert.created no canal privado users.{userId}. Os eventos são simulados.
 */
class AlertForwardServiceTest extends TestCase
{
    private const USER_ID = '9b2d7e14-1c3a-4f5e-8a90-6d4c2b1e7f03';

    /** Mensagem publicada pelo ms-alerts (secção 5). */
    private const MESSAGE = [
        'alertId' => 'c1e8b3f0-5d2a-4e7b-9a14-2f6d8c0b7e95',
        'userId' => self::USER_ID,
        'vehicleId' => '3f6c1a52-8a7e-4c2b-9d61-0b8f2e7a4c11',
        'type' => 'MANUTENCAO',
        'trigger' => 'KM',
        'title' => 'Óleo e filtro de óleo',
        'partId' => '5a0d9c3e-7b21-4f68-8e4a-1c9b6d2f0a77',
        'deadlineId' => null,
        'dueDate' => null,
        'targetKm' => 10000,
        'kmRemaining' => 900,
        'createdAt' => '2026-11-22T21:51:01Z',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([AlertCreated::class]);
        Log::spy();
    }

    private function handle(string $message): void
    {
        $this->app->make(AlertForwardService::class)->handle($message);
    }

    public function test_sends_the_alert_to_the_private_channel_of_its_user_in_the_shape_of_get_alerts(): void
    {
        $this->handle(json_encode(self::MESSAGE + ['extra' => 'ignorado']));

        Event::assertDispatchedTimes(AlertCreated::class, 1);
        Event::assertDispatched(AlertCreated::class, function (AlertCreated $event): bool {
            $this->assertEquals([new PrivateChannel('users.'.self::USER_ID)], $event->broadcastOn());
            $this->assertSame('alert.created', $event->broadcastAs());

            // Alert do GET /alerts: alertId passa a id, status ABERTO e closedAt null; sem userId nem campos extra.
            $this->assertSame([
                'id' => 'c1e8b3f0-5d2a-4e7b-9a14-2f6d8c0b7e95',
                'vehicleId' => '3f6c1a52-8a7e-4c2b-9d61-0b8f2e7a4c11',
                'type' => 'MANUTENCAO',
                'trigger' => 'KM',
                'status' => 'ABERTO',
                'title' => 'Óleo e filtro de óleo',
                'partId' => '5a0d9c3e-7b21-4f68-8e4a-1c9b6d2f0a77',
                'deadlineId' => null,
                'dueDate' => null,
                'targetKm' => 10000,
                'kmRemaining' => 900,
                'createdAt' => '2026-11-22T21:51:01Z',
                'closedAt' => null,
            ], $event->broadcastWith());

            return true;
        });
    }

    public static function invalidMessages(): array
    {
        $message = self::MESSAGE;
        unset($message['alertId']);

        return [
            'A1 JSON partido' => ['{"alertId": "c1e8b3f0'],
            'A2 sem alertId' => [json_encode($message)],
            'A2 userId que não é UUID' => [json_encode(['userId' => 'not-a-uuid'] + self::MESSAGE)],
        ];
    }

    #[DataProvider('invalidMessages')]
    public function test_an_invalid_message_is_logged_and_sends_nothing(string $message): void
    {
        $this->handle($message);

        Event::assertNotDispatched(AlertCreated::class);
        Log::shouldHaveReceived('warning')->once();
    }
}
