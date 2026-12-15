<?php

namespace Tests\Feature;

use App\Models\KeepzSavedCard;
use App\Services\KeepzSavedCards;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class KeepzSavedCardsTest extends TestCase
{
    private const TOKEN = '5f4bca37-9579-4eba-845e-2bc15e2b4683';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        Schema::create('users', fn (Blueprint $table) => $table->id());
        DB::table('users')->insert([['id' => 7], ['id' => 8]]);
        (require database_path('migrations/2026_12_15_090000_create_keepz_saved_cards_table.php'))->up();
    }

    public function test_saved_card_is_tokenized_encrypted_and_scoped(): void
    {
        $cards = app(KeepzSavedCards::class);
        $consent = CarbonImmutable::now()->subMinute();
        $cards->remember(7, 'live', ['token' => self::TOKEN, 'cardMask' => '4111111111111111'], $consent);
        $this->assertSame(0, KeepzSavedCard::count());

        $source = ['token' => self::TOKEN, 'cardMask' => '411111******1111', 'cardBrand' => 'VISA'];
        $cards->remember(7, 'live', $source, $consent);
        $cards->remember(7, 'live', $source, $consent);
        $this->assertSame(1, KeepzSavedCard::count());
        $card = $cards->active(7, 'live')->sole();
        $this->assertSame('1111', $card->last_four);
        $this->assertSame(self::TOKEN, $card->token);
        $this->assertStringNotContainsString(self::TOKEN, (string) $card->getRawOriginal('token'));
        $this->assertArrayNotHasKey('token', $card->toArray());
        $this->assertFalse($cards->active(8, 'live')->exists());
        $this->assertFalse($cards->active(7, 'sandbox')->exists());

        $cards->forget(8, $card->id);
        $this->assertTrue($cards->active(7, 'live')->exists());
        $cards->forget(7, $card->id);
        $cards->remember(7, 'live', $source, $consent);
        $this->assertFalse($cards->active(7, 'live')->exists());
        $this->assertNull($card->fresh()->token);
    }
}
