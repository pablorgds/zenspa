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

class ProfessionalConcludeRaceTest extends TestCase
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

    public function test_concluding_and_the_reception_cancelling_together_never_leave_a_concluded_refund(): void
    {
        $date = Carbon::now()->addDays(21)->toDateString();
        $pro = Professional::factory()->create();
        $professionalUser = User::factory()->create();
        $pro->user_id = $professionalUser->id;
        $pro->save();
        $booking = Booking::create([
            'user_id' => User::factory()->create()->id,
            'service_id' => Service::factory()->create(['price' => 190])->id,
            'professional_id' => $pro->id,
            'date' => $date,
            'time' => '10:00',
            'status' => Booking::STATUS_CONFIRMED,
            'payment_method' => 'pix',
            'price' => 190,
        ]);
        Transaction::create(['booking_id' => $booking->id, 'amount' => 190, 'type' => 'entrada', 'description' => 'x']);
        $admin = User::factory()->create(['is_admin' => true]);

        $conclude = $this->spawn('a', $professionalUser, ['status' => 'concluído'], "/api/professional/bookings/{$booking->id}", 'PATCH');
        $cancel = $this->spawn('b', $admin, [], "/api/admin/bookings/{$booking->id}/cancel");

        DB::disconnect('sqlite');
        $conclude->start();
        $cancel->start();
        $conclude->wait();
        $cancel->wait();

        DB::reconnect('sqlite');
        $results = [
            $this->readResult($this->raceDir.'/a.json'),
            $this->readResult($this->raceDir.'/b.json'),
        ];
        $detail = json_encode($results)."\n".$conclude->getErrorOutput().$cancel->getErrorOutput();

        $this->assertSame(0, $conclude->getExitCode(), $detail);
        $this->assertSame(0, $cancel->getExitCode(), $detail);
        $this->assertContains($results[0]['status'], [200, 422], $detail);
        $this->assertSame(200, $results[1]['status'], $detail);

        $fresh = Booking::query()->find($booking->id);
        $refunds = Transaction::query()->where('booking_id', $booking->id)->where('type', 'estorno')->count();
        $this->assertSame(1, $refunds, $detail);
        $this->assertSame(Booking::STATUS_CANCELLED, $fresh->status, $detail);
    }

    private function spawn(string $slot, User $user, array $payload, string $path, string $method = 'POST'): Process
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
                $method,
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
