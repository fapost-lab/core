<?php

declare(strict_types=1);

namespace Tests\Unit\Domains\Conversation;

use App\Domains\Conversation\Enums\DeliveryStatus;
use App\Domains\Conversation\Enums\MessageDirection;
use App\Domains\Conversation\Store\Postgres\ConversationPartitionManager;
use App\Domains\Conversation\Store\Postgres\PostgresConversationStore;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * A receipt is an UPDATE ... RETURNING, so it has to go to the write connection. Without a wrapping transaction
 * (the other store test uses one, where the read PDO is the write PDO) a read replica would refuse it.
 */
final class PostgresConversationStoreWriteConnectionTest extends TestCase
{
    private const CHANNEL_ID = '00000000-0000-4000-8000-0000000000c1';

    private const ASSISTANT_ID = '00000000-0000-4000-8000-0000000000a1';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('conversation_messages');

        Schema::create('conversation_messages', function (Blueprint $table): void {
            $table->temporary();
            $table->uuid('id')->primary();
            $table->uuid('assistant_id');
            $table->uuid('channel_id');
            $table->string('provider_message_id');
            $table->string('direction', 16);
            $table->string('status', 16);
        });
    }

    protected function tearDown(): void
    {
        DB::connection()->setReadPdo(null);
        Schema::dropIfExists('conversation_messages');

        parent::tearDown();
    }

    public function test_a_receipt_is_written_through_the_write_connection(): void
    {
        DB::table('conversation_messages')->insert([
            'id'                  => '00000000-0000-4000-8000-0000000000b1',
            'assistant_id'        => self::ASSISTANT_ID,
            'channel_id'          => self::CHANNEL_ID,
            'provider_message_id' => 'pmid-1',
            'direction'           => MessageDirection::Outbound->value,
            'status'              => DeliveryStatus::Sent->value,
        ]);

        DB::connection()->setReadPdo(static fn () => throw new RuntimeException('The receipt went to the read connection.'));

        $store = new PostgresConversationStore(new ConversationPartitionManager(app('db')));
        $moved = $store->updateStatus(self::CHANNEL_ID, 'pmid-1', DeliveryStatus::Delivered);

        DB::connection()->setReadPdo(null);

        $this->assertSame(self::ASSISTANT_ID, $moved);
        $this->assertSame('delivered', DB::table('conversation_messages')->where('id', '00000000-0000-4000-8000-0000000000b1')->value('status'));
    }
}
