<?php

namespace Tests\Feature;

use App\Http\Controllers\API\SpecialTasks;
use App\Services\SpecialTasks\SpecialTaskRolloverService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SpecialTaskCompletionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        Schema::create('special_tasks', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('status')->default('ongoing');
            $table->dateTime('start_date')->nullable();
            $table->dateTime('end_date')->nullable();
            $table->boolean('is_canceled')->default(false);
            $table->dateTime('moved_to_no_date_at')->nullable();
            $table->timestamps();
        });

        Schema::create('sub_tasks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('special_task_id');
            $table->string('name');
            $table->string('status')->default('ongoing');
            $table->timestamps();
        });

        Schema::create('logs', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description');
            $table->string('type');
            $table->timestamps();
        });
    }

    public function test_completing_special_task_completes_its_open_subtasks(): void
    {
        $taskId = DB::table('special_tasks')->insertGetId([
            'name' => 'Private task',
            'status' => 'ongoing',
        ]);

        foreach (['ongoing', 'pending', 'completed', 'canceled', 'rejected'] as $status) {
            DB::table('sub_tasks')->insert([
                'special_task_id' => $taskId,
                'name' => $status,
                'status' => $status,
            ]);
        }

        $response = app(SpecialTasks::class)->changeSpecialTaskToCompleted(
            Request::create('/change/special/task/to/completed', 'POST', [
                'special_task_id' => $taskId,
            ]),
        );

        $this->assertSame('success', $response->getData(true)['status']);
        $this->assertDatabaseHas('special_tasks', ['id' => $taskId, 'status' => 'completed']);
        $this->assertDatabaseHas('sub_tasks', ['name' => 'ongoing', 'status' => 'completed']);
        $this->assertDatabaseHas('sub_tasks', ['name' => 'pending', 'status' => 'completed']);
        $this->assertDatabaseHas('sub_tasks', ['name' => 'canceled', 'status' => 'canceled']);
        $this->assertDatabaseHas('sub_tasks', ['name' => 'rejected', 'status' => 'rejected']);
    }

    public function test_rollover_catches_up_all_ended_weeks_and_can_be_retried(): void
    {
        $rows = [
            ['name' => 'older', 'start_date' => '2026-12-02 08:00:00'],
            ['name' => 'friday', 'start_date' => '2026-12-18 23:00:00'],
            ['name' => 'current', 'start_date' => '2026-12-19 00:00:00'],
            ['name' => 'future', 'start_date' => '2026-12-25 00:00:00'],
            ['name' => 'canceled', 'start_date' => '2026-12-10 08:00:00', 'is_canceled' => true],
            ['name' => 'completed', 'start_date' => '2026-12-10 08:00:00', 'status' => 'completed'],
            ['name' => 'moved', 'start_date' => '2026-12-10 08:00:00', 'moved_to_no_date_at' => '2026-12-12 00:00:00'],
            ['name' => 'undated', 'start_date' => null],
        ];
        foreach ($rows as $row) {
            DB::table('special_tasks')->insert($row);
        }

        $service = app(SpecialTaskRolloverService::class);
        $asOf = Carbon::parse('2026-12-22 11:00:00', 'Asia/Hebron');
        $this->assertSame(2, $service->moveEndingWeekToNoDate($asOf));
        $this->assertSame(0, $service->moveEndingWeekToNoDate($asOf));
        $this->assertDatabaseHas('special_tasks', ['name' => 'older', 'end_date' => '2026-12-04 23:59:59']);
        $this->assertDatabaseHas('special_tasks', ['name' => 'friday', 'end_date' => '2026-12-18 23:59:59']);
        $this->assertDatabaseHas('special_tasks', ['name' => 'moved', 'moved_to_no_date_at' => '2026-12-12 00:00:00']);
        foreach (['current', 'future', 'canceled', 'completed', 'undated'] as $name) {
            $this->assertDatabaseHas('special_tasks', ['name' => $name, 'moved_to_no_date_at' => null]);
        }
    }
}
