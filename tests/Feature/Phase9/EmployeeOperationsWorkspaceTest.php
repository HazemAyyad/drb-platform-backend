<?php

namespace Tests\Feature\Phase9;

use App\Models\Platform\PlatformUser;
use App\Models\Platform\StoreMembership;
use App\Models\User;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\StoreTokenIssuer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase8StorefrontTestCase;

class EmployeeOperationsWorkspaceTest extends Phase8StorefrontTestCase
{
    private string $adminToken;

    private string $mediaRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mediaRoot = 'F:/retail-platform-build-cache/employee-private-media-tests/'.Str::uuid();
        config()->set('tenant_operations.files_root', $this->mediaRoot.'/files');
        config()->set('tenant_operations.backup_root', $this->mediaRoot.'/backups');
        config()->set('app.url', 'https://platform.example');
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            app(TenantExecution::class)->run($store, function () use ($key) {
                (require database_path('migrations/2026_11_29_000002_create_employee_operation_requests_table.php'))->up();
                User::forceCreate(['id' => 1, 'name' => 'Admin '.$key, 'email' => 'admin-'.$key.'@example.test', 'type' => 'admin', 'password' => Hash::make('synthetic-only')]);
                foreach ([2, 3] as $id) {
                    User::forceCreate(['id' => $id, 'name' => 'Staff '.$key.$id, 'email' => 'staff-'.$key.$id.'@example.test', 'type' => 'employee', 'password' => Hash::make('synthetic-only')]);
                    DB::table('employee_details')->insert(['id' => $id - 1, 'user_id' => $id, 'is_suspended' => false, 'salary' => 2000, 'debts' => 0,
                        'number_of_work_hours' => 8, 'hour_work_price' => 20, 'weekly_days_off' => '["friday"]']);
                }
                foreach ([[1, 1, false], [2, 2, false], [3, 1, true]] as [$id, $employee, $paused]) {
                    DB::table('employee_tasks')->insert(['id' => $id, 'employee_id' => $employee, 'name' => 'Task '.$key.$id,
                        'status' => 'pending', 'is_paused' => $paused, 'is_canceled' => false, 'task_recurrence' => 'noRepeat',
                        'requires_admin_review' => true, 'is_forced_to_upload_img' => false, 'points' => 5,
                        'start_time' => now()->subHour(), 'end_time' => now()->addHour(), 'created_at' => now(), 'updated_at' => now()]);
                }
            });
            $this->memberships[$key]->update(['tenant_user_id' => 2, 'role' => 'employee']);
            $this->tokens[$key] = app(StoreTokenIssuer::class)->issue($this->owner, $this->memberships[$key]);
        }
        $admin = PlatformUser::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'synthetic-only', 'status' => 'active']);
        $member = StoreMembership::create(['store_id' => $this->stores['a']->id, 'platform_user_id' => $admin->id,
            'tenant_user_id' => 1, 'role' => 'owner', 'status' => 'active']);
        $this->adminToken = app(StoreTokenIssuer::class)->issue($admin, $member);
    }

    private function operation(string $path, array $body, ?string $id = null, string $store = 'a', bool $admin = false)
    {
        return $this->postJson('/api/'.$path, $body, ['Authorization' => 'Bearer '.($admin ? $this->adminToken : $this->tokens[$store]),
            'X-Store-ID' => $this->stores[$store]->id, 'X-Operation-ID' => $id ?? (string) Str::uuid()]);
    }

    private function rows(string $store, string $table): int
    {
        return (int) $this->anchors[$store]->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();
    }

    public function test_own_task_start_submit_and_admin_review_reuse_the_original_state_machine_once(): void
    {
        $id = (string) Str::uuid();
        $this->operation('employee/task/start', ['employee_task_id' => 1], $id)->assertJsonPath('status', 'success');
        $this->operation('employee/task/start', ['employee_task_id' => 1], $id)->assertJsonPath('status', 'success');
        $this->assertSame(1, $this->rows('a', 'employee_task_timeline'));
        $this->operation('employee/task/submit', ['employee_task_id' => 1, 'employee_notes' => 'Submitted by staff'])->assertJsonPath('status', 'success');
        $this->assertSame('waiting_review', $this->anchors['a']->query('SELECT status FROM employee_tasks WHERE id=1')->fetchColumn());
        $approval = (string) Str::uuid();
        $this->operation('employee/task/approve', ['employee_task_id' => 1], $approval, admin: true)->assertJsonPath('status', 'success');
        $count = $this->rows('a', 'employee_points_logs');
        $this->assertGreaterThan(0, $count);
        $this->operation('employee/task/approve', ['employee_task_id' => 1], $approval, admin: true)->assertJsonPath('status', 'success');
        $this->assertSame($count, $this->rows('a', 'employee_points_logs'));
        $this->assertSame('completed', $this->anchors['a']->query('SELECT status FROM employee_tasks WHERE id=1')->fetchColumn());
        $this->assertSame('pending', $this->anchors['b']->query('SELECT status FROM employee_tasks WHERE id=1')->fetchColumn());
    }

    public function test_foreign_and_paused_tasks_review_escalation_and_reused_keys_are_denied(): void
    {
        foreach ([2, 3] as $id) {
            $this->operation('employee/task/start', ['employee_task_id' => $id])->assertForbidden();
        }
        $this->operation('employee/task/approve', ['employee_task_id' => 1])->assertForbidden();
        $this->operation('show/employee/task', ['employee_task_id' => 2])->assertForbidden();
        $nonce = (string) Str::uuid();
        $this->operation('employee/task/start', ['employee_task_id' => 1], $nonce)->assertJsonPath('status', 'success');
        $this->operation('employee/add/loan/order', ['loan_value' => 100], $nonce)->assertStatus(409);
        $this->assertSame(0, $this->rows('a', 'employee_orders'));
    }

    public function test_loan_requests_are_pending_idempotent_and_never_change_salary_or_other_employees(): void
    {
        $id = (string) Str::uuid();
        $this->operation('employee/add/loan/order', ['loan_value' => 100], $id)->assertJsonPath('status', 'success');
        $this->operation('employee/add/loan/order', ['loan_value' => 100], $id)->assertJsonPath('status', 'success');
        $this->assertSame(1, $this->rows('a', 'employee_orders'));
        $this->assertSame(0, $this->rows('b', 'employee_orders'));
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT debts FROM employee_details WHERE id=1')->fetchColumn());
        $this->assertSame('2000', (string) $this->anchors['a']->query('SELECT salary FROM employee_details WHERE id=1')->fetchColumn());
        $this->getJson('/api/employee/orders', ['Authorization' => 'Bearer '.$this->tokens['a']])->assertJsonCount(1, 'orders')->assertJsonPath('orders.0.type', 'loan')->assertJsonPath('orders.0.status', 'pending');
        $this->operation('employee/add/loan/order', ['loan_value' => 200, 'employee_id' => 2])->assertForbidden();
        $this->operation('employee/add/overtime/order', ['overtime_value' => 2])->assertJsonPath('status', 'success');
    }

    public function test_admin_employee_view_can_submit_a_pending_loan_for_the_selected_employee(): void
    {
        $headers = ['Authorization' => 'Bearer '.$this->adminToken, 'X-Operation-ID' => (string) Str::uuid()];
        $path = '/api/employee/add/loan/order';
        $body = ['loan_value' => 100];
        $this->postJson($path, $body, $headers)->assertForbidden();

        $view = $this->postJson('/api/admin/impersonate-employee/1', [], $headers)
            ->assertOk()->json('employee_view');
        $delegated = $headers;
        $delegated['Authorization'] .= '.view.'.$view;
        $this->postJson($path, $body + ['employee_id' => 2], $delegated)->assertForbidden();
        $this->postJson('/api/employee/add/overtime/order', ['overtime_value' => 1], $delegated)->assertForbidden();

        $this->postJson($path, $body, $delegated)->assertOk()->assertJsonPath('status', 'success');
        $this->postJson($path, $body, $delegated)->assertOk()->assertJsonPath('status', 'success');
        $this->assertSame(1, $this->rows('a', 'employee_orders'));
        $this->assertSame(0, $this->rows('b', 'employee_orders'));
        $order = $this->anchors['a']->query('SELECT employee_id, status FROM employee_orders')->fetch();
        $this->assertSame(1, (int) $order['employee_id']);
        $this->assertSame('pending', $order['status']);
    }

    public function test_request_ledger_failure_rolls_back_task_and_order_changes(): void
    {
        $this->anchors['a']->exec("CREATE TRIGGER reject_operation BEFORE INSERT ON employee_operation_requests BEGIN SELECT RAISE(ABORT, 'synthetic-ledger-failure'); END");
        $this->operation('employee/task/start', ['employee_task_id' => 1])->assertStatus(500)->assertDontSee('synthetic-ledger-failure');
        $this->assertSame('pending', $this->anchors['a']->query('SELECT status FROM employee_tasks WHERE id=1')->fetchColumn());
        $this->assertSame(0, $this->rows('a', 'employee_task_timeline'));
        $this->operation('employee/add/loan/order', ['loan_value' => 100])->assertStatus(500);
        $this->assertSame(0, $this->rows('a', 'employee_orders'));
    }

    public function test_approved_advance_debits_its_tenant_box_and_debt_exactly_once(): void
    {
        $this->operation('employee/add/loan/order', ['loan_value' => 100])->assertJsonPath('status', 'success');
        $this->anchors['a']->exec("INSERT INTO boxes(id,name,type,total,is_shown,currency,user_id) VALUES(1,'Synthetic cash','main',1000,1,'شيكل',1)");
        $this->operation('approve/employee/loan/order', ['employee_order_id' => 1, 'loan_value' => 100, 'box_id' => 1])->assertForbidden();
        $id = (string) Str::uuid();
        $body = ['employee_order_id' => 1, 'loan_value' => 100, 'box_id' => 1];
        $this->operation('approve/employee/loan/order', $body, $id, admin: true)->assertJsonPath('status', 'success');
        $this->operation('approve/employee/loan/order', $body, $id, admin: true)->assertJsonPath('status', 'success');
        $this->operation('approve/employee/loan/order', $body, admin: true)->assertJsonPath('status', 'error');
        $this->assertSame(900, (int) $this->anchors['a']->query('SELECT total FROM boxes WHERE id=1')->fetchColumn());
        $this->assertSame(100, (int) $this->anchors['a']->query('SELECT debts FROM employee_details WHERE id=1')->fetchColumn());
        $this->assertSame(1, $this->rows('a', 'box_logs'));
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT debts FROM employee_details WHERE id=1')->fetchColumn());
    }

    public function test_coassigned_task_can_start_but_another_store_gets_no_assignment(): void
    {
        $this->anchors['a']->exec('INSERT INTO employee_task_assignees(employee_task_id,employee_id) VALUES(2,1)');
        $this->operation('employee/task/start', ['employee_task_id' => 2])->assertJsonPath('status', 'success');
        $this->operation('employee/task/start', ['employee_task_id' => 2], store: 'b')->assertForbidden();
    }

    public function test_occurrence_and_subtask_routes_keep_the_original_workflow_and_ownership(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], function () {
            DB::table('employee_task_templates')->insert(['id' => 1, 'employee_id' => 1, 'name' => 'Recurring', 'is_active' => true, 'requires_admin_review' => true]);
            DB::table('employee_task_occurrences')->insert(['id' => 1, 'template_id' => 1, 'employee_id' => 1, 'name' => 'Occurrence',
                'status' => 'pending', 'requires_admin_review' => true, 'is_forced_to_upload_img' => false, 'scheduled_date' => now()->toDateString(), 'created_at' => now()]);
            DB::table('sub_employee_tasks')->insert(['id' => 1, 'employee_task_id' => 1, 'name' => 'Part', 'status' => 'pending', 'is_forced_to_upload_img' => false, 'bonus_points' => 2, 'created_at' => now()]);
        });
        $this->operation('employee/task/start', ['occurrence_id' => 1])->assertJsonPath('status', 'success');
        $this->operation('employee/task/submit', ['occurrence_id' => 1])->assertJsonPath('status', 'success');
        $this->operation('employee/task/approve', ['occurrence_id' => 1], admin: true)->assertJsonPath('status', 'success');
        $this->assertSame('completed', $this->anchors['a']->query('SELECT status FROM employee_task_occurrences WHERE id=1')->fetchColumn());
        $this->operation('change/sub/employee/task/to/completed', ['sub_task_id' => 1])->assertJsonPath('status', 'success');
        $this->assertSame('completed', $this->anchors['a']->query('SELECT status FROM sub_employee_tasks WHERE id=1')->fetchColumn());
        $this->operation('employee/task/start', ['employee_task_id' => 2, 'occurrence_id' => 1])->assertStatus(422);
    }

    private function proof(?string $nonce = null)
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aS2sAAAAASUVORK5CYII=');

        $file = UploadedFile::fake()->createWithContent('proof.png', $png);
        try {
            return $this->post('/api/employee/edit/employee/task/images', ['employee_task_id' => 1,
                'employee_img' => [$file]],
                ['Authorization' => 'Bearer '.$this->tokens['a'], 'X-Operation-ID' => $nonce ?? (string) Str::uuid(), 'Accept' => 'application/json']);
        } finally {
            // Real HTTP uploads have no fake tmpfile handle; Windows defers unlink
            // until the test factory's handle is closed at the request boundary.
            fclose($file->tempFile);
        }
    }

    public function test_proof_upload_is_private_and_signed_reads_recheck_session_and_store(): void
    {
        $this->proof()->assertJsonPath('status', 'success');
        $name = json_decode($this->anchors['a']->query('SELECT employee_img FROM employee_tasks WHERE id=1')->fetchColumn(), true)[0];
        $path = $this->mediaRoot.'/files/tenants/'.$this->stores['a']->id.'/employee-media/EmployeeTasksImages/'.$name;
        $this->assertFileExists($path);
        $this->assertFileDoesNotExist(public_path('EmployeeTasksImages/'.$name));
        $details = $this->operation('show/employee/task', ['employee_task_id' => 1])->assertJsonPath('status', 'success')->json();
        $links = array_values(array_filter(Arr::flatten($details), fn ($value) => is_string($value) && str_starts_with($value, 'https://platform.example/api/platform-media/')));
        $this->assertNotEmpty($links, json_encode($details));
        $url = $links[0];
        $this->assertNull(parse_url($url, PHP_URL_QUERY));
        $segments = explode('/', parse_url($url, PHP_URL_PATH), 8);
        $this->assertTrue(ctype_digit($segments[5]));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $segments[6]);
        $legacy = implode('/', array_slice($segments, 0, 5)).'/'.$segments[7].'?expires='.$segments[5].'&signature='.$segments[6];
        $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Cache-Control', 'no-store, no-transform, private');
        $this->get($legacy)->assertOk();
        $this->get(str_replace($this->stores['a']->id, $this->stores['b']->id, $url))->assertNotFound();
        $this->get(strtok($legacy, '?'))->assertNotFound();
        $this->get($legacy.'&expires=1')->assertNotFound();
        $this->get(str_replace('/'.$segments[5].'/', '/1/', $url))->assertNotFound();
        $this->get(str_replace($segments[6], str_repeat('0', 64), $url))->assertNotFound();
        $this->get(str_replace($segments[6], str_repeat('0', 64), $url).'?expires='.$segments[5].'&signature='.$segments[6])->assertNotFound();
        $this->get(preg_replace('/signature=[a-f0-9]+/', 'signature='.str_repeat('0', 64), $legacy))->assertNotFound();
        $this->memberships['a']->update(['status' => 'suspended']);
        $this->get($url)->assertUnauthorized();
    }

    public function test_imported_task_filenames_with_interior_spaces_receive_private_encoded_links(): void
    {
        $name = 'legacy proof ٢٠٢٦ copy.png';
        $folder = $this->mediaRoot.'/files/tenants/'.$this->stores['a']->id.'/employee-media/AdminEmployeeTasksImages';
        File::ensureDirectoryExists($folder);
        file_put_contents($folder.'/'.$name, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aS2sAAAAASUVORK5CYII='));
        app(TenantExecution::class)->run($this->stores['a'], fn () => DB::table('employee_tasks')
            ->where('id', 1)->update(['admin_img' => json_encode([$name])]));
        $details = $this->operation('show/employee/task', ['employee_task_id' => 1])->assertJsonPath('status', 'success')->json();
        $links = array_values(array_filter(Arr::flatten($details), fn ($value) => is_string($value)
            && str_starts_with($value, 'https://platform.example/api/platform-media/')
            && str_ends_with($value, rawurlencode($name))));
        $this->assertNotEmpty($links);
        $this->get($links[0])->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get(str_replace($this->stores['a']->id, $this->stores['b']->id, $links[0]))->assertNotFound();
        foreach ([' leading.png', 'trailing.png ', '../proof.png', "bad\nname.png"] as $invalid) {
            try {
                app(\App\Services\Platform\EmployeePrivateMedia::class)->path('AdminEmployeeTasksImages/'.$invalid);
                $this->fail('Unsafe imported filename accepted.');
            } catch (\App\Tenancy\TenantAccessDenied $expected) {
                $this->assertSame('private_media_unavailable', $expected->getResponse()->getData(true)['code']);
            }
        }
    }

    public function test_failed_proof_transaction_removes_only_its_new_private_upload(): void
    {
        $this->anchors['a']->exec("CREATE TRIGGER reject_proof BEFORE INSERT ON employee_operation_requests BEGIN SELECT RAISE(ABORT, 'synthetic-proof-failure'); END");
        $this->proof()->assertStatus(500);
        $this->assertNull($this->anchors['a']->query('SELECT employee_img FROM employee_tasks WHERE id=1')->fetchColumn());
        $root = $this->mediaRoot.'/files/tenants/'.$this->stores['a']->id.'/employee-media';
        $this->assertSame([], is_dir($root) ? File::allFiles($root) : []);
    }

    private function signatureData(): string
    {
        $image = imagecreatetruecolor(160, 80);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagesetthickness($image, 4);
        $ink = imagecolorallocate($image, 15, 15, 25);
        imageline($image, 15, 60, 70, 20, $ink);
        imageline($image, 70, 20, 110, 60, $ink);
        imageline($image, 110, 60, 145, 25, $ink);
        ob_start();
        imagepng($image);
        $png = ob_get_clean();
        imagedestroy($image);

        return 'data:image/png;base64,'.base64_encode($png);
    }

    public function test_signature_and_payroll_receipt_are_private_owned_and_replay_safe(): void
    {
        $nonce = (string) Str::uuid();
        $body = ['name' => 'My signature', 'source' => 'manual', 'signature' => $this->signatureData()];
        $created = $this->operation('employee/signatures', $body, $nonce)->assertJsonPath('status', 'success');
        $this->operation('employee/signatures', $body, $nonce)->assertJsonPath('status', 'success');
        $this->assertSame(1, $this->rows('a', 'employee_signatures'));
        $this->assertSame(0, $this->rows('b', 'employee_signatures'));
        $this->get($created->json('signature.processed_path'))->assertOk();
        $this->anchors['a']->exec("INSERT INTO salary_payment_items(id,employee_id,amount_paid,receipt_status,receipt_hash) VALUES(1,1,500,'pending','synthetic-hash'),(2,2,600,'pending','other-hash')");
        $headers = ['Authorization' => 'Bearer '.$this->tokens['a']];
        $this->getJson('/api/employee/payroll/receipts', $headers)->assertJsonCount(1, 'receipts.data');
        $this->getJson('/api/employee/payroll/receipts/2', $headers)->assertNotFound();
        $this->getJson('/api/employee/payroll/receipts/1', $headers)->assertJsonPath('receipt.company.name', $this->stores['a']->name);
        $id = (string) Str::uuid();
        $ack = ['signature_id' => $created->json('signature.id')];
        $result = $this->operation('employee/payroll/receipts/1/acknowledge', $ack, $id)->assertJsonPath('status', 'success')->assertJsonPath('receipt.receipt_status', 'received');
        $hash = $result->json('receipt.receipt_hash');
        $this->operation('employee/payroll/receipts/1/acknowledge', $ack, $id)->assertJsonPath('receipt.receipt_hash', $hash);
        $this->get($result->json('receipt.employee_signature_path'))->assertOk();
        $this->assertSame(1, $this->rows('a', 'admin_notifications'));
        $this->operation('employee/payroll/receipts/1/dispute', ['reason' => 'Too late'])->assertStatus(422);
        $this->assertSame('pending', $this->anchors['a']->query('SELECT receipt_status FROM salary_payment_items WHERE id=2')->fetchColumn());
        $this->assertSame(0, $this->rows('a', 'box_logs'));
    }

    public function test_inbox_filters_ownership_and_requires_operation_identity_for_mutations(): void
    {
        $this->anchors['a']->exec("INSERT INTO employee_notifications(id,employee_id,title,body,type,is_read) VALUES(1,1,'Own','Message','test',0),(2,2,'Other','Private','test',0)");
        $headers = ['Authorization' => 'Bearer '.$this->tokens['a']];
        $this->getJson('/api/employee/notifications', $headers)->assertJsonCount(1, 'notifications.data');
        $this->getJson('/api/employee/notifications/unread-count', $headers)->assertJsonPath('unread_count', 1);
        $this->postJson('/api/employee/notifications/1/read', [], $headers)->assertStatus(422);
        $this->operation('employee/notifications/1/read', [])->assertJsonPath('status', 'success');
        $this->operation('employee/notifications/2/read', [])->assertJsonPath('status', 'error');
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT is_read FROM employee_notifications WHERE id=2')->fetchColumn());
        $this->getJson('/api/employee/notifications?employee_id=2', $headers)->assertForbidden();
    }

    public function test_reminder_creation_replays_201_and_own_completion_cannot_cross_assignment(): void
    {
        $body = ['employee_ids' => [1, 2], 'title' => 'Synthetic work reminder', 'scheduled_at' => now()->addHour()->toDateTimeString()];
        $id = (string) Str::uuid();
        $created = $this->operation('employee-reminders', $body, $id, admin: true)->assertCreated()->assertJsonPath('status', 'success');
        $this->operation('employee-reminders', $body, $id, admin: true)->assertCreated()->assertExactJson($created->json());
        $this->assertSame(2, $this->rows('a', 'employee_reminders'));
        $this->assertSame(0, $this->rows('b', 'employee_reminders'));
        $headers = ['Authorization' => 'Bearer '.$this->tokens['a']];
        $this->getJson('/api/employee/reminders', $headers)->assertJsonCount(1, 'reminders.data');
        $this->getJson('/api/employee-reminders', $headers)->assertForbidden();
        $this->operation('employee/reminders/2/done', [])->assertForbidden();
        $this->operation('employee/reminders/1/snooze', ['minutes' => 30])->assertJsonPath('occurrence.status', 'snoozed');
        $nonce = (string) Str::uuid();
        $this->operation('employee/reminders/1/done', [], $nonce)->assertJsonPath('occurrence.status', 'done');
        $history = $this->rows('a', 'employee_reminder_histories');
        $this->operation('employee/reminders/1/done', [], $nonce)->assertJsonPath('occurrence.status', 'done');
        $this->assertSame($history, $this->rows('a', 'employee_reminder_histories'));
        $this->anchors['a']->exec('UPDATE employee_reminder_occurrences SET employee_id=2 WHERE id=1');
        $this->operation('employee/reminders/1/done', [], $nonce)->assertForbidden();
    }

    public function test_suggestions_keep_anonymity_ownership_review_and_creation_replay(): void
    {
        $body = ['title' => 'Synthetic idea', 'message' => 'Synthetic proposal', 'is_anonymous' => true];
        $id = (string) Str::uuid();
        $created = $this->operation('employee/suggestions', $body, $id)->assertCreated()->assertJsonPath('status', 'success');
        $this->operation('employee/suggestions', $body, $id)->assertCreated()->assertExactJson($created->json());
        $this->assertSame(1, $this->rows('a', 'employee_suggestions'));
        $this->assertSame(0, $this->rows('b', 'employee_suggestions'));
        $staff = ['Authorization' => 'Bearer '.$this->tokens['a'], 'X-Operation-ID' => (string) Str::uuid()];
        $admin = ['Authorization' => 'Bearer '.$this->adminToken, 'X-Operation-ID' => (string) Str::uuid()];
        $this->getJson('/api/admin/employee-suggestions', $staff)->assertForbidden();
        $this->getJson('/api/admin/employee-suggestions', $admin)->assertJsonPath('suggestions.data.0.employee_id', null)->assertJsonPath('suggestions.data.0.employee_name', 'مخفي');
        $this->putJson('/api/admin/employee-suggestions/1', ['status' => 'reviewed', 'admin_note' => 'Reviewed'], $staff)->assertForbidden();
        $this->putJson('/api/admin/employee-suggestions/1', ['status' => 'reviewed', 'admin_note' => 'Reviewed'], $admin)->assertJsonPath('suggestion.status', 'reviewed');
        $this->getJson('/api/employee/suggestions', $staff)->assertJsonPath('suggestions.data.0.admin_note', 'Reviewed');
        $this->putJson('/api/employee/suggestions/1', ['message' => 'Updated'], $staff)->assertJsonPath('suggestion.status', 'new')->assertJsonPath('suggestion.admin_note', null);
        $this->anchors['a']->exec('UPDATE employee_suggestions SET employee_id=2 WHERE id=1');
        $this->putJson('/api/employee/suggestions/1', ['message' => 'Foreign edit'], $staff)->assertForbidden();
        $this->deleteJson('/api/employee/suggestions/1', [], $staff)->assertForbidden();
        $this->getJson('/api/employee/suggestions', $staff)->assertJsonCount(0, 'suggestions.data');
        $this->operation('employee/suggestions', $body, $id)->assertCreated();
    }

    public function test_communication_creation_failure_rolls_back_all_history_and_records(): void
    {
        $this->anchors['a']->exec("CREATE TRIGGER reject_communication BEFORE INSERT ON employee_operation_requests BEGIN SELECT RAISE(ABORT, 'synthetic-communication-failure'); END");
        $this->operation('employee/suggestions', ['message' => 'Rollback'])->assertStatus(500);
        $this->assertSame(0, $this->rows('a', 'employee_suggestions'));
        $this->operation('employee-reminders', ['employee_ids' => [1], 'title' => 'Rollback', 'scheduled_at' => now()->addHour()->toDateTimeString()], admin: true)->assertStatus(500);
        foreach (['employee_reminders', 'employee_reminder_occurrences', 'employee_reminder_histories'] as $table) {
            $this->assertSame(0, $this->rows('a', $table));
        }
    }

    private function employeeSupport(string $suffix = '', array $body = [], ?string $nonce = null, bool $admin = false)
    {
        config()->set('platform.storefront_support_enabled', true);

        return $this->operation('platform-employee-support/conversations'.$suffix, $body, $nonce, admin: $admin);
    }

    public function test_employee_help_desk_is_owned_reviewable_and_separate_from_customer_and_legacy_threads(): void
    {
        $nonce = (string) Str::uuid();
        $body = ['subject' => 'Synthetic help', 'message' => 'Private employee message'];
        $created = $this->employeeSupport(body: $body, nonce: $nonce)->assertCreated();
        $thread = $created->json('conversation.id');
        $first = $created->json('support_message.id');
        $this->employeeSupport(body: $body, nonce: $nonce)->assertCreated()->assertJsonPath('conversation.id', $thread);
        $this->assertSame(1, $this->rows('a', 'support_conversations'));
        $this->assertSame(1, $this->rows('a', 'support_messages'));
        $this->assertSame(0, $this->rows('b', 'support_messages'));
        $this->getJson('/api/platform-employee-support/conversations?source=employee', ['Authorization' => 'Bearer '.$this->tokens['a']])
            ->assertOk()->assertJsonCount(1, 'conversations.data')->assertJsonPath('can_manage_support', false);
        $this->getJson('/api/platform-employee-support/conversations/'.$thread, ['Authorization' => 'Bearer '.$this->adminToken])
            ->assertOk()->assertJsonPath('can_manage_support', true)->assertJsonPath('messages.data.0.body', 'Private employee message');
        $this->getJson('/api/platform-employee-support/conversations/'.$thread, ['Authorization' => 'Bearer '.$this->tokens['b']])->assertNotFound();
        $this->getJson('/api/platform-support/conversations/'.$thread, ['Authorization' => 'Bearer '.$this->adminToken])->assertNotFound();
        $this->getJson('/api/support/conversations', ['Authorization' => 'Bearer '.$this->tokens['a']])->assertStatus(503);
        $reply = $this->employeeSupport('/'.$thread.'/messages', ['message' => 'Private support response', 'client_message_id' => (string) Str::uuid()], admin: true)->assertCreated();
        $last = $reply->json('support_message.id');
        $this->getJson('/api/platform-employee-support/conversations/unread-count', ['Authorization' => 'Bearer '.$this->tokens['a']])->assertJsonPath('unread_count', 1);
        $this->employeeSupport('/'.$thread.'/read', ['last_seen_message_id' => $first], admin: true)->assertJsonPath('conversation.support_unread_count', 0);
        $this->employeeSupport('/'.$thread.'/read', ['last_seen_message_id' => $last])->assertJsonPath('conversation.employee_unread_count', 0);
        $this->postJson('/api/platform-employee-support/conversations/'.$thread.'/typing', ['is_typing' => true],
            ['Authorization' => 'Bearer '.$this->tokens['a'], 'X-Operation-ID' => (string) Str::uuid()])->assertOk();
        $this->getJson('/api/platform-employee-support/conversations/'.$thread, ['Authorization' => 'Bearer '.$this->adminToken])->assertJsonPath('typing.is_typing', true);
        $this->employeeSupport('/'.$thread.'/messages/'.$last.'/reaction', ['reaction' => '👍'])->assertJsonPath('support_message.my_reaction', '👍');
        $this->assertSame(1, $this->rows('a', 'support_message_reactions'));
        $this->putJson('/api/platform-employee-support/conversations/'.$thread.'/status', ['status' => 'closed'],
            ['Authorization' => 'Bearer '.$this->tokens['a'], 'X-Operation-ID' => (string) Str::uuid()])->assertForbidden();
        $this->putJson('/api/platform-employee-support/conversations/'.$thread.'/status', ['status' => 'closed'],
            ['Authorization' => 'Bearer '.$this->adminToken, 'X-Operation-ID' => (string) Str::uuid()])->assertOk();
        $this->employeeSupport('/'.$thread.'/messages', ['message' => 'Closed', 'client_message_id' => (string) Str::uuid()])->assertStatus(409);
        $this->anchors['a']->exec('UPDATE support_conversations SET employee_id=2 WHERE id='.(int) $thread);
        $this->employeeSupport(body: $body, nonce: $nonce)->assertCreated(); // creation snapshot, not a resource mutation
        $this->employeeSupport('/'.$thread.'/read', ['last_seen_message_id' => $last])->assertForbidden();
        $this->getJson('/api/platform-employee-support/conversations/'.$thread, ['Authorization' => 'Bearer '.$this->tokens['a']])->assertForbidden();
    }

    private function employeeSupportProof(array $body, ?string $nonce = null, string $suffix = '')
    {
        config()->set('platform.storefront_support_enabled', true);
        $file = UploadedFile::fake()->createWithContent('proof.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aS2sAAAAASUVORK5CYII='));
        try {
            return $this->post('/api/platform-employee-support/conversations'.$suffix, $body + ['attachments' => [$file]],
                ['Authorization' => 'Bearer '.$this->tokens['a'], 'Accept' => 'application/json', 'X-Operation-ID' => $nonce ?? (string) Str::uuid()]);
        } finally {
            fclose($file->tempFile);
        }
    }

    public function test_employee_help_attachments_are_private_refresh_on_replay_and_compare_content(): void
    {
        $nonce = (string) Str::uuid();
        $created = $this->employeeSupportProof(['message' => 'Image'], $nonce)->assertCreated();
        $url = $created->json('support_message.attachments.0.url');
        $this->assertStringStartsWith('https://platform.example/api/platform-media/', $url);
        $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, no-transform, private');
        $this->assertStringContainsString('/SupportAttachments/', $url);
        $this->assertStringNotContainsString('https://platform.example', $this->anchors['a']->query('SELECT response_data FROM employee_operation_requests LIMIT 1')->fetchColumn());
        $this->assertFileDoesNotExist(public_path('support/attachments/1'));
        $this->travel(16)->minutes();
        $this->get($url)->assertNotFound();
        $fresh = $this->employeeSupportProof(['message' => 'Image'], $nonce)->assertCreated()->json('support_message.attachments.0.url');
        $this->get($fresh)->assertOk();
        $this->travelBack();
        $thread = $created->json('conversation.id');
        $id = (string) Str::uuid();
        $body = ['message' => 'Attached reply', 'client_message_id' => $id];
        $sent = $this->employeeSupportProof($body, suffix: '/'.$thread.'/messages')->assertCreated();
        $this->employeeSupportProof($body, suffix: '/'.$thread.'/messages')->assertOk()->assertJsonPath('replayed', true)
            ->assertJsonPath('support_message.id', $sent->json('support_message.id'));
        $this->employeeSupport('/'.$thread.'/messages', $body)->assertStatus(422);
        $this->assertSame(2, $this->rows('a', 'support_message_attachments'));
        $this->assertSame(0, $this->rows('b', 'support_message_attachments'));
    }

    public function test_help_ledger_failure_rolls_back_threads_notifications_and_new_private_files(): void
    {
        $this->anchors['a']->exec("CREATE TRIGGER reject_help BEFORE INSERT ON employee_operation_requests BEGIN SELECT RAISE(ABORT, 'synthetic-help-ledger-failure'); END");
        $this->employeeSupportProof(['message' => 'Rollback'])->assertStatus(500);
        foreach (['support_conversations', 'support_messages', 'support_message_attachments', 'admin_notifications'] as $table) {
            $this->assertSame(0, $this->rows('a', $table));
        }
        $root = $this->mediaRoot.'/files/tenants/'.$this->stores['a']->id.'/employee-media';
        $this->assertSame([], is_dir($root) ? File::allFiles($root) : []);
    }

    public function test_help_desk_rechecks_delegation_before_replay_and_denies_source_or_identity_injection(): void
    {
        config()->set('platform.storefront_support_enabled', true);
        $this->anchors['a']->exec("INSERT INTO permissions(id,name_en) VALUES(81,'Technical Support')");
        $this->anchors['a']->exec('INSERT INTO employee_permissions(employee_id,permission_id) VALUES(1,81)');
        app(TenantExecution::class)->run($this->stores['a'], fn () => \App\Models\SupportConversation::forceCreate([
            'id' => 8, 'source' => 'employee', 'employee_id' => 2, 'requester_user_id' => 3, 'status' => 'open',
            'employee_unread_count' => 0, 'requester_unread_count' => 0, 'support_unread_count' => 0]));
        $nonce = (string) Str::uuid();
        $body = ['message' => 'Delegated reply', 'client_message_id' => (string) Str::uuid()];
        $this->employeeSupport('/8/messages', $body, $nonce)->assertCreated();
        $this->anchors['a']->exec('DELETE FROM employee_permissions WHERE permission_id=81');
        $this->employeeSupport('/8/messages', $body, $nonce)->assertForbidden();
        $this->assertSame(1, $this->rows('a', 'support_messages'));
        $this->employeeSupport(body: ['message' => 'Spoof', 'employee_id' => 2])->assertForbidden();
        $this->getJson('/api/platform-employee-support/conversations?source=online_store', ['Authorization' => 'Bearer '.$this->tokens['a']])->assertForbidden();
        config()->set('platform.storefront_support_enabled', false);
        $this->getJson('/api/platform-employee-support/conversations', ['Authorization' => 'Bearer '.$this->tokens['a']])->assertStatus(503);
    }

    public function test_employee_support_rejects_executable_media_without_creating_threads_or_files(): void
    {
        config()->set('platform.storefront_support_enabled', true);
        $file = UploadedFile::fake()->createWithContent('attack.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        try {
            $this->post('/api/platform-employee-support/conversations', ['message' => 'Unsafe file', 'attachments' => [$file]],
                ['Authorization' => 'Bearer '.$this->tokens['a'], 'Accept' => 'application/json', 'X-Operation-ID' => (string) Str::uuid()])->assertStatus(422);
        } finally {
            fclose($file->tempFile);
        }
        $this->assertSame(0, $this->rows('a', 'support_conversations'));
        $this->assertSame(0, $this->rows('a', 'support_messages'));
    }

    public function test_help_media_type_uses_detected_content_instead_of_the_client_filename(): void
    {
        config()->set('platform.storefront_support_enabled', true);
        $wav = pack('a4Va4a4VvvVVvva4V', 'RIFF', 36, 'WAVE', 'fmt ', 16, 1, 1, 8000, 16000, 2, 16, 'data', 0);
        File::ensureDirectoryExists($this->mediaRoot);
        $inputFile = $this->mediaRoot.'/synthetic-upload';
        file_put_contents($inputFile, $wav);
        // The fake factory guesses MIME from its filename; use the real detector.
        $file = new UploadedFile($inputFile, 'misleading-image.jpg', null, UPLOAD_ERR_OK, true);
        try {
            $result = $this->post('/api/platform-employee-support/conversations', ['attachments' => [$file]],
                ['Authorization' => 'Bearer '.$this->tokens['a'], 'Accept' => 'application/json', 'X-Operation-ID' => (string) Str::uuid()])
                ->assertCreated()->assertJsonPath('support_message.message_type', 'audio')->assertJsonPath('support_message.attachments.0.type', 'audio');
            $this->assertStringEndsWith('.wav', $result->json('support_message.attachments.0.url'));
            $this->get($result->json('support_message.attachments.0.url'))->assertOk();
        } finally {
            if (is_file($inputFile)) unlink($inputFile);
        }
    }
}
