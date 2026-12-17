<?php

namespace Tests\Feature;

use App\Models\Availability;
use App\Models\Booking;
use App\Models\Professional;
use App\Models\Transaction;
use App\Models\Service;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class BookingRefundRaceTest extends TestCase
{
    private string $database;

    private string $raceDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->database = '/tmp/zenspa-slot-race-'.getmypid().'.sqlite';
        $this->raceDir = '/tmp/zenspa-slot-race-'.getmypid();

        if (file_exists($this->database)) {
            unlink($this->database);
        }
        if (is_dir($this->raceDir)) {
            array_map('unlink', glob($this->raceDir.'/*') ?: []);
            rmdir($this->raceDir);
        }

        touch($this->database);
        mkdir($this->raceDir);

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', $this->database);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        $this->artisan('migrate', ['--force' => true]);

        $tables = DB::select("SELECT name FROM sqlite_master WHERE type = 'table'");
        $listed = DB::select('pragma database_list');
        if ($tables === []) {
            throw new \RuntimeException('race migrate missed the file: '.json_encode($listed));
        }
    }

    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        if (file_exists($this->database)) {
            unlink($this->database);
        }
        if (is_dir($this->raceDir)) {
            array_map('unlink', glob($this->raceDir.'/*') ?: []);
            rmdir($this->raceDir);
        }

        parent::tearDown();
    }

    public function test_two_simultaneous_cancellations_refund_once(): void
    {
        $date = Carbon::now()->addDays(21)->toDateString();
        $pro = Professional::factory()->create();
        $service = Service::factory()->create(['price' => 190]);
        $booking = Booking::create([
            'user_id' => User::factory()->create()->id,
            'service_id' => $service->id,
            'professional_id' => $pro->id,
            'date' => $date,
            'time' => '10:00',
            'status' => Booking::STATUS_PENDING,
            'payment_method' => 'pix',
            'price' => 190,
        ]);
        Transaction::create(['booking_id' => $booking->id, 'amount' => 190, 'type' => 'entrada', 'description' => 'x']);
        $admin = User::factory()->create(['is_admin' => true]);

        $first = $this->spawn('a', $admin, [], "/api/admin/bookings/{$booking->id}/cancel");
        $second = $this->spawn('b', $admin, [], "/api/admin/bookings/{$booking->id}/cancel");

        DB::disconnect('sqlite');
        $first->start();
        $second->start();
        $first->wait();
        $second->wait();

        DB::reconnect('sqlite');
        $results = [
            $this->readResult($this->raceDir.'/a.json'),
            $this->readResult($this->raceDir.'/b.json'),
        ];
        $detail = json_encode($results)."\n".$first->getErrorOutput().$second->getErrorOutput();

        $this->assertSame(0, $first->getExitCode(), $detail);
        $this->assertSame(0, $second->getExitCode(), $detail);
        $this->assertSame([200, 200], array_column($results, 'status'), $detail);
        $this->assertSame(1, Transaction::query()->where('booking_id', $booking->id)->where('type', 'estorno')->count(), $detail);
    }

    private function spawn(string $slot, User $user, array $payload, string $path): Process
    {
        $result = $this->raceDir.'/'.$slot.'.json';

        return new Process(
            [
                PHP_BINARY,
                base_path('tests/Support/post_booking.php'),
                $this->database,
                $this->raceDir,
                $slot,
                $user->createToken('race')->plainTextToken,
                json_encode($payload),
                $result,
                $path,
            ],
            base_path(),
            null,
            null,
            30
        );
    }

    private function readResult(string $path): array
    {
        if (! file_exists($path)) {
            return ['status' => 0, 'body' => ['missing' => $path]];
        }

        return json_decode((string) file_get_contents($path), true);
    }
}
