<?php
declare(strict_types=1);

function rmPath(string $value, ?string $folder = null): ?string {
    $url = parse_url($value);
    if ($url === false || isset($url['host']) && !in_array(strtolower($url['host']), ['dr-bike.shop', 'www.dr-bike.shop'], true)) return null;
    if (isset($url['scheme']) && !in_array(strtolower($url['scheme']), ['http', 'https'], true)) return null;
    $path = ltrim(rawurldecode($url['path'] ?? ''), '/');
    if (str_starts_with($path, 'public/')) $path = substr($path, 7);
    if (!str_contains($path, '/') && $folder !== null) {
        if (in_array($folder, ['AssetsMedia', 'DestructionsMedia', 'Expenses/ExpensesMedia'], true)) $folder .= preg_match('/\.(?:mp4|mov|webm|avi|mkv|wmv|3gp)$/iD', $path) ? '/videos' : '/images';
        $path = $folder.'/'.$path;
    }
    if ($path === '' || str_contains($path, '\\') || str_contains($path, ':') || str_contains($path, "\0")
        || array_intersect(explode('/', $path), ['', '.', '..'])) return null;
    return $path;
}
function rmValues($value, ?string $folder, array &$paths, array &$stats): void {
    if (is_array($value)) {
        foreach ($value as $key => $entry) {
            $hint = $folder;
            if (in_array($folder, ['AssetsMedia', 'DestructionsMedia', 'Expenses/ExpensesMedia'], true) && in_array($key, ['images', 'videos'], true)) $hint .= '/'.$key;
            if (is_int($key) || is_array($entry) || in_array($key, ['path','url','image_path','image_url','imageUrl','video_path','media_path','media_url','poster_path','poster_url','file_path','original_path','processed_path'], true)) rmValues($entry, $hint, $paths, $stats);
        }
        return;
    }
    if (!is_string($value) || $value === '' || $value === 'null') return;
    if (str_starts_with($value, 'data:')) { $stats['inline']++; return; }
    $decoded = json_decode($value, true);
    if (is_array($decoded) || is_string($decoded) && $decoded !== $value) { rmValues($decoded, $folder, $paths, $stats); return; }
    $host = parse_url($value, PHP_URL_HOST);
    if (is_string($host) && !in_array(strtolower($host), ['dr-bike.shop','www.dr-bike.shop'], true)) { $stats['external']++; return; }
    $path = rmPath($value, $folder);
    if ($path === null) { $stats['rejected']++; return; }
    if (!preg_match('/\.(?:jpe?g|png|webp|gif|avif|bmp|tiff?|heic|heif|svg|mp4|mov|webm|avi|mkv|wmv|3gp|mp3|m4a|aac|ogg|wav|pdf|docx?|xlsx?|zip|txt)$/iD', $path)) return;
    $paths[$path] = true;
}
function rmFields(): array {
    return [
        'employee_details'=>['employee_img'=>'EmployeeImages','document_img'=>'EmployeeDocumetImages'],
        'employee_tasks'=>['employee_img'=>'EmployeeTasksImages','admin_img'=>'AdminEmployeeTasksImages','audio'=>'employeeTasksAudio'],
        'employee_task_templates'=>['admin_img'=>'AdminEmployeeTasksImages','audio'=>'employeeTasksAudio'],
        'employee_task_occurrences'=>['employee_img'=>'EmployeeTasksImages','admin_img'=>'AdminEmployeeTasksImages','audio'=>'employeeTasksAudio'],
        'employee_task_occurrence_subtasks'=>['employee_img'=>'EmployeeSubTasks/EmployeeImages','admin_img'=>'EmployeeSubTasks/AdminImages'],
        'employee_task_template_subtasks'=>['admin_img'=>'EmployeeSubTasks/AdminImages'],
        'sub_employee_tasks'=>['employee_img'=>'EmployeeSubTasks/EmployeeImages','admin_img'=>'EmployeeSubTasks/AdminImages'],
        'employee_signatures'=>['original_path'=>'EmployeeSignatures/Originals','processed_path'=>'EmployeeSignatures/Processed'],
        'salary_payment_items'=>['employee_signature_path'=>'SalaryReceipts/Signatures','employee_signature_original_path'=>'SalaryReceipts/SignatureOriginals'],
        'app_development_task_attachments'=>['path'=>null], 'note_attachments'=>['path'=>null], 'support_message_attachments'=>['path'=>null],
        'assets'=>['media'=>'AssetsMedia'], 'categories'=>['imageUrl'=>null], 'sub_categories'=>['imageUrl'=>null],
        'customers'=>['ID_image'=>'customerImages/ID','license_image'=>'customerImages/License'], 'sellers'=>['ID_image'=>'sellerImages/ID','license_image'=>'sellerImages/License'],
        'debts'=>['receipt_image'=>'DebtsReceipts'], 'debt_transactions'=>['receipt_images'=>'DebtsReceipts'], 'deposits'=>['receipt_image'=>null], 'draws'=>['receipt_image'=>null],
        'destructions'=>['media'=>'DestructionsMedia'], 'expenses'=>['media'=>'Expenses/ExpensesMedia','invoice_img'=>'Expenses/InvoiceImages'], 'maintenance'=>['files'=>'MaintenanceFiles'],
        'special_tasks'=>['admin_img'=>'SpecialTasksAdminImages','audio'=>'SpecialTasksAudio'], 'sub_tasks'=>['admin_img'=>'SupSpecialTasksAdminImages'],
        'employee_points_logs'=>['image_path'=>null], 'users'=>['profile_image_path'=>'EmployeeImages'],
        'incoming_checks'=>['front_image'=>'IncomingCheckImages/front','back_image'=>'IncomingCheckImages/back'], 'outgoing_checks'=>['back_image'=>null],
        'normal_image_products'=>['imageUrl'=>null], 'view_image_products'=>['imageUrl'=>null], 'image3d_products'=>['imageUrl'=>null], 'notification_sounds'=>['file_path'=>null], 'offer_packages'=>['image_path'=>null],
        'online_store_banners'=>['image_path'=>null], 'online_store_categories'=>['image_path'=>null], 'online_store_popup_campaigns'=>['image_path'=>null],
        'online_store_media_presentations'=>['store_media_path'=>null,'media_metadata'=>null], 'products'=>['videoUrl'=>null,'inventory_web_image'=>null],
        'profit_sales'=>['image_path'=>null,'video_path'=>null], 'projects'=>['images'=>null], 'salary_payment_batches'=>['media'=>null,'invoice_img'=>null],
        'size_colors'=>['image_url'=>null], 'social_messages'=>['media_url'=>null], 'whatsapp_messages'=>['media_url'=>null], 'stock_image_exports'=>['file_path'=>null],
    ];
}
const RM_PUBLIC = ['normal_image_products.imageUrl','view_image_products.imageUrl','image3d_products.imageUrl','size_colors.image_url','categories.imageUrl','sub_categories.imageUrl','online_store_banners.image_path','online_store_categories.image_path','online_store_popup_campaigns.image_path','online_store_media_presentations.store_media_path','products.videoUrl'];
function rmSave(string $path, array $data): void {
    rpAssert(!file_exists($path) && !is_link($path), 'new_delta_receipt_required');
    $bytes = json_encode($data, JSON_THROW_ON_ERROR); $handle = fopen($path, 'x');
    rpAssert(is_resource($handle), 'delta_receipt_unavailable'); chmod($path, 0600);
    rpAssert(fwrite($handle, $bytes) === strlen($bytes), 'delta_receipt_incomplete'); fclose($handle);
}
function rmScanDelta(PDO $next,string $namespace,array $registry): array {
    $original = '/home/u227071417/domains/dr-bike.shop/public_html/dr-bike';
    $files = []; $updates = []; $missing = []; $reused = []; $stats = ['inline'=>0,'external'=>0,'rejected'=>0]; $seen = [];
    foreach (rmFields() as $table => $columns) foreach ($columns as $column => $folder) {
        $query = $next->query('SELECT id,`'.$column.'` AS value FROM `'.$table.'` WHERE `'.$column.'` IS NOT NULL');
        while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
            $paths = []; rmValues($row['value'],$folder,$paths,$stats);
            foreach (array_keys($paths) as $path) {
                $public = in_array($table.'.'.$column,RM_PUBLIC,true); $target = null; $name = $registry['references'][$path] ?? null;
                if (is_string($name) && isset($registry['files'][$name])) $target = $registry['files'][$name]['path'];
                elseif (is_file($namespace.'/employee-media/'.$path) && !is_link($namespace.'/employee-media/'.$path)
                    && realpath($namespace.'/employee-media/'.$path) === $namespace.'/employee-media/'.$path) $target = 'employee-media/'.$path;
                if ($target !== null) {
                    rpAssert(!is_link($namespace.'/'.$target) && is_file($namespace.'/'.$target) && realpath($namespace.'/'.$target) === $namespace.'/'.$target, 'delta_reused_file_invalid');
                    $reused[$target] = true;
                    if ($public) rpAssert(is_string($name) && str_starts_with($target,'public/imported/'), 'delta_public_file_not_registered');
                } else {
                    $candidates = [$original.'/public/'.$path,$original.'/storage/app/public/'.$path,$original.'/storage/app/'.$path,$original.'/storage/app/private/'.$path,
                        dirname($original).'/'.$path,dirname($original).'/public/'.$path];
                    if (str_starts_with($path,'storage/')) $candidates[] = $original.'/storage/app/public/'.substr($path,8);
                    if ($table === 'expenses' && $column === 'media') foreach (['Expenses/ExpensesMedia','ExpensesMedia','ExpensesMedia/images','ExpensesMedia/videos'] as $oldFolder) $candidates[] = $original.'/public/'.$oldFolder.'/'.basename($path);
                    $found = [];
                    foreach (array_unique($candidates) as $candidate) if (is_file($candidate) && !is_link($candidate) && realpath($candidate) === $candidate) $found[$candidate] = true;
                    rpAssert(count($found) <= 1,'ambiguous_delta_source');
                    if (!$found) { $missing[$table.'.'.$column][$path] = true; continue; }
                    $source = array_key_first($found); $size = filesize($source);
                    rpAssert($size > 0 && $size <= 512*1024*1024,'delta_file_size_limit');
                    $digest = hash_file('sha256',$source); $extension = strtolower(pathinfo($source,PATHINFO_EXTENSION));
                    $name = $digest.'.'.$extension;
                    if ($public) {
                        $mime = mime_content_type($source);
                        $safeSvg = $mime === 'image/svg+xml' && $extension === 'svg' && App\Services\Platform\SafeImportedSvg::valid(file_get_contents($source));
                        rpAssert(in_array($mime,['image/jpeg','image/png','image/webp','image/gif'],true) && in_array($extension,['jpg','jpeg','png','webp','gif'],true) || $mime === 'video/mp4' && $extension === 'mp4' || $safeSvg,'unsafe_delta_public_media');
                        $target = 'public/imported/'.$name;
                    } elseif ($folder !== null && preg_match('/^(?:employee_|sub_employee_tasks|salary_payment_items)/D',$table)) $target = 'employee-media/'.$path;
                    else $target = 'employee-media/ImportedAssets/'.$name;
                    if (file_exists($namespace.'/'.$target)) {
                        rpAssert(!is_link($namespace.'/'.$target) && realpath($namespace.'/'.$target) === $namespace.'/'.$target && hash_file('sha256',$namespace.'/'.$target) === $digest,'delta_immutable_target_conflict');
                        $reused[$target] = true;
                    } else $files[$target] = ['source'=>$source,'bytes'=>$size,'sha256'=>$digest];
                    if (str_contains($target,'/ImportedAssets/') || $public) {
                        $registry['files'][$name] = ['path'=>$target,'bytes'=>$size,'sha256'=>$digest];
                        if ($public && ($safeSvg ?? false)) $registry['files'][$name]['safe_svg'] = true;
                        rpAssert(!isset($registry['references'][$path]) || $registry['references'][$path] === $name,'delta_reference_conflict');
                        $registry['references'][$path] = $name;
                    }
                }
                if ($public) {
                    $after = 'tenants/'.RP_STORE.'/public/imported/'.$name;
                    $registry['references'][$after] = $name;
                    if ($row['value'] !== $after) $updates[$table.'.'.$column.'.'.$row['id']] = ['table'=>$table,'column'=>$column,'id'=>$row['id'],'before'=>$row['value'],'after'=>$after];
                }
            }
        }
    }
    return compact('files','updates','registry','missing','stats','reused');
}
if (defined('RM_LIBRARY_ONLY')) return;
try {
    umask(0077); ini_set('display_errors','0'); ini_set('log_errors','0');
    $input = $envelope['payload'] ?? [];
    if (!in_array($input['media_action'] ?? '', ['preview','copy'], true)) throw new RuntimeException('explicit_media_delta_action_required');
    define('RP_LIBRARY_ONLY',true); eval(base64_decode($envelope['review_library'],true));
    extract(rpOpenReview($input), EXTR_SKIP);
    $namespace = $release.'/storage/app/tenant-files/tenants/'.RP_STORE;
    // The deployment keeps tenant-files inside the shared storage tree.
    $namespace = realpath($namespace);
    rpAssert(in_array($namespace, [$release.'/storage/app/tenant-files/tenants/'.RP_STORE,RP_ROOT.'/shared/storage/app/tenant-files/tenants/'.RP_STORE],true), 'delta_namespace_changed');
    $registryPath = $namespace.'/imported-media.json'; $registry = rpJson($registryPath); $registryHash = hash_file('sha256',$registryPath);
    rpAssert(($registry['format'] ?? '') === 1 && ($registry['store_id'] ?? '') === RP_STORE, 'delta_registry_scope_changed');
    extract(rmScanDelta($next,$namespace,$registry),EXTR_OVERWRITE);
    foreach ([$old,$next,$central] as $db) $db->exec('ROLLBACK');
    ksort($files); ksort($updates); ksort($registry['files']); ksort($registry['references']);
    $plan = ['source_sha256'=>RP_SOURCE,'registry_before_sha256'=>$registryHash,'namespace'=>$namespace,'files'=>$files,'updates'=>array_values($updates),'registry'=>$registry,'missing'=>$missing,'stats'=>$stats];
    $review = hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR));
    $planPath = $directory.'/media-delta-plan-'.$review.'.json';
    if (is_file($planPath)) rpAssert(rpJson($planPath) === $plan,'delta_plan_changed'); else rmSave($planPath,$plan);
    $bytes = array_sum(array_column($files,'bytes'));
    $summary = ['review'=>$review,'new_files'=>count($files),'new_bytes'=>$bytes,'reused_files'=>count($reused),'catalog_url_updates'=>count($updates),
        'missing_by_field'=>array_map('count',$missing),'stats'=>$stats,'database_writes'=>false,'application_binding_changed'=>false,'original_files_changed'=>false,'copied'=>false];
    if ($input['media_action'] === 'copy') {
        rpAssert(is_string($input['review'] ?? null) && hash_equals($review,$input['review']),'reviewed_delta_plan_changed');
        rpAssert($stats['rejected'] === 0 && $bytes <= 512*1024*1024,'delta_copy_budget_or_paths_require_review');
        $root = $directory.'/media-delta-files';
        rpAssert(!is_link($root),'delta_stage_linked'); if (!is_dir($root)) rpAssert(mkdir($root,0700),'delta_stage_failed');
        rpAssert(realpath($root) === $root && disk_free_space($root) > $bytes+100*1024*1024,'delta_stage_space_required');
        foreach ($files as $target => $file) {
            $destination = $root.'/'.$target; $parent = $root;
            foreach (explode('/',dirname($target)) as $component) { $parent .= '/'.$component; rpAssert(!is_link($parent),'delta_stage_linked'); if (!is_dir($parent)) rpAssert(mkdir($parent,0700),'delta_parent_failed'); rpAssert(realpath($parent) === $parent,'delta_parent_changed'); }
            rpAssert(!is_link($destination),'delta_destination_linked');
            if (!file_exists($destination)) {
                $temp = $destination.'.incoming-'.bin2hex(random_bytes(8)); $sourceHandle = fopen($file['source'],'rb'); $targetHandle = fopen($temp,'x');
                rpAssert(is_resource($sourceHandle) && is_resource($targetHandle),'delta_stream_failed'); chmod($temp,0600);
                try { rpAssert(stream_copy_to_stream($sourceHandle,$targetHandle) === $file['bytes'],'delta_copy_incomplete'); }
                finally { fclose($sourceHandle); fclose($targetHandle); }
                rpAssert(hash_file('sha256',$temp) === $file['sha256'] && hash_file('sha256',$file['source']) === $file['sha256'] && !file_exists($destination) && rename($temp,$destination),'delta_source_or_copy_changed');
            }
            rpAssert(is_file($destination) && filesize($destination) === $file['bytes'] && hash_file('sha256',$destination) === $file['sha256'],'delta_staged_copy_changed');
        }
        $done = $directory.'/media-delta-complete-'.$review.'.json';
        if (!is_file($done)) rmSave($done,$summary+['completed_at'=>gmdate(DATE_ATOM)]);
        $summary['copied'] = true;
    }
    echo json_encode($summary,JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    echo json_encode(['error'=>preg_match('/^[a-z_]{1,90}$/D',$error->getMessage()) ? $error->getMessage() : 'refresh_media_delta_failed','type'=>get_class($error)]).PHP_EOL; exit(3);
}
