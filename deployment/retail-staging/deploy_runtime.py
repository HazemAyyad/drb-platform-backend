"""Hash-guarded Phase9 code update for the already-owned retail staging release.

Preview is read-only. Apply backs up every replaced byte before promoting new
classes, then routes/config. No env, uploads, dependencies or database access.
"""
import argparse
import hashlib
import json
from pathlib import Path
import re
import shlex
import stat
import subprocess
import sys
import uuid

from deploy_files import PRIVATE, PUBLIC, DOMAIN, write_new

ROOT = Path(__file__).resolve().parents[2]
RUNTIME_REVISION = '43f6cce'
SUPPORT_TARGETS = {
    'app/Http/Controllers/API/PlatformSupportController.php',
    'app/Http/Middleware/EnsureApplicationMode.php',
    'app/Services/Storefront/CustomerSupport.php',
    'app/Services/Support/SupportMessageManager.php',
    'app/Tenancy/Runtime/SupportRealtime.php',
}
EMPLOYEE_MIGRATIONS = (
    '2026_11_20_100000_create_inventory_web_portal',
    '2026_11_28_000001_add_is_paused_to_employee_tasks',
    '2026_11_29_000001_create_employee_attendance_requests_table',
    '2026_11_29_000002_create_employee_operation_requests_table',
    '2026_11_29_000003_create_employee_push_outbox_table',
    '2026_11_29_000004_create_employee_identity_outbox_table',
)


def git(*args):
    return subprocess.check_output(['git', *args], cwd=ROOT)


def targets():
    names = git('diff-tree', '--no-commit-id', '--name-only', '-r', RUNTIME_REVISION).decode().splitlines()
    return sorted({name for name in names if name.startswith(('app/', 'config/', 'routes/', 'database/platform-migrations/'))} | SUPPORT_TARGETS)


def completion_targets(manifest, revision, limited=None):
    """Compare committed runtime source to the complete deployed patch chain."""
    if git('diff', '--name-only', manifest['source_revision'], revision, '--', 'composer.json', 'composer.lock').strip():
        raise ValueError('dependency_update_requires_separate_release')
    names = git('diff', '--name-only', manifest['source_revision'], revision, '--',
                'app', 'bootstrap', 'config', 'routes', 'resources/views', 'database/migrations', 'database/platform-migrations').decode().splitlines()
    result = []
    for name in sorted(set(names)):
        if limited is not None and name not in limited:
            continue
        if (not re.fullmatch(r'[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*', name)
                or '..' in name.split('/') or not name.endswith('.php')
                or not (name.startswith(('app/', 'config/', 'routes/', 'resources/views/', 'database/migrations/', 'database/platform-migrations/'))
                        or name in ['bootstrap/app.php', 'bootstrap/providers.php'])):
            raise ValueError('unexpected_completion_source')
        try:
            after = git('show', revision+':'+name)
        except subprocess.CalledProcessError:
            raise ValueError('source_deletion_requires_review') from None
        if hashlib.sha256(after).hexdigest() != expected_hash(manifest, name):
            result.append(name)
    return result


def promotion_order(changes):
    last = ['app/Providers/AppServiceProvider.php', 'app/Providers/PlatformRuntimeServiceProvider.php',
            'app/Http/Controllers/API/PlatformSupportController.php',
            'app/Services/Platform/InventoryWorkspace.php',
            'app/Services/Platform/EmployeeOperationsWorkspace.php',
            'app/Tenancy/TenantRuntime.php', 'app/Http/Kernel.php', 'app/Http/Middleware/EnsureApplicationMode.php',
            'config/platform_runtime.php', 'config/app.php', 'app/Console/Kernel.php',
            'routes/platform_api.php', 'routes/api.php', 'config/platform.php']
    fresh = [name for name, (before, _) in changes.items() if before is None and name not in last]
    existing = [name for name in changes if name not in last and name not in fresh]
    return fresh+existing+[name for name in last if name in changes]


def expected_hash(manifest, name):
    digest = None
    before = subprocess.run(['git', 'show', manifest['source_revision']+':'+name], cwd=ROOT, capture_output=True)
    if before.returncode == 0:
        digest = hashlib.sha256(before.stdout).hexdigest()
    for patch in manifest.get('runtime_patches', []):
        digest = patch.get('files', {}).get(name, digest)
    return digest


def validate_manifest(manifest):
    release = manifest.get('private_release', '')
    if (manifest.get('domain') != DOMAIN or manifest.get('public_root') != PUBLIC
            or not re.fullmatch(re.escape(PRIVATE)+r'/releases/[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}', release)
            or not re.fullmatch('[0-9a-f]{40}', manifest.get('source_revision', ''))):
        raise ValueError('unexpected_staging_scope')
    return release


def inspect(sftp, path, wanted):
    if sftp.normalize(path.rsplit('/', 1)[0]) != path.rsplit('/', 1)[0]:
        raise ValueError('linked_source_parent')
    try:
        info = sftp.lstat(path)
    except FileNotFoundError:
        if wanted is None:
            return None
        raise ValueError('missing_source_baseline')
    if not stat.S_ISREG(info.st_mode):
        raise ValueError('source_not_regular')
    with sftp.open(path, 'rb') as stream:
        data = stream.read()
    if hashlib.sha256(data).hexdigest() != wanted:
        raise ValueError('source_baseline_changed:'+path.rsplit('/', 1)[-1])
    return data


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--release', required=True, type=Path)
    parser.add_argument('--apply', action='store_true')
    parser.add_argument('--employee-completion', action='store_true', help='Deploy reviewed committed compatibility changes from the recorded staging baseline')
    parser.add_argument('--only-migrations', action='store_true', help='Stage the six additive schema files before activating dependent APIs')
    parser.add_argument('--employee-media-only', action='store_true', help='Promote only the reviewed private employee media service')
    parser.add_argument('--imported-media-only', action='store_true', help='Promote only the five reviewed imported-media contracts')
    parser.add_argument('--sales-reads-only', action='store_true', help='Promote only selected sales reads and the administrative employee list boundary')
    parser.add_argument('--sales-operations-only', action='store_true', help='Promote only audited sales operations and their private media/provider boundaries')
    parser.add_argument('--customer-support-images-only', action='store_true', help='Promote only the customer chat image transport and private capability readers')
    parser.add_argument('--boxes-only', action='store_true', help='Promote only audited box operations and their transactional boundary')
    parser.add_argument('--inventory-only', action='store_true', help='Promote only inventory contracts and owned product-image capabilities')
    parser.add_argument('--products-only', action='store_true', help='Promote only native product CRUD, catalog and owned media contracts')
    parser.add_argument('--purchases-only', action='store_true', help='Promote only selected-store purchasing and private evidence contracts')
    parser.add_argument('--checks-only', action='store_true', help='Promote only check contracts, private pictures and isolated SMS settings')
    parser.add_argument('--reports-only', action='store_true', help='Promote only scoped administrative reports and bookkeeping contracts')
    parser.add_argument('--maintenance-only', action='store_true', help='Promote only maintenance contracts and private service media')
    parser.add_argument('--finance-only', action='store_true', help='Promote only financial contracts, private evidence and buffered exports')
    parser.add_argument('--inventory-extras-only', action='store_true', help='Promote reviewed inventory offers, closeouts, combinations and owned Excel export')
    parser.add_argument('--inventory-files-only', action='store_true', help='Promote reviewed product import and scoped ZIP export contracts')
    parser.add_argument('--customer-support-media-only', action='store_true', help='Promote private customer chat media and engagement contracts')
    parser.add_argument('--shared-statement-only', action='store_true', help='Promote tenant-bound public debt statements and shop identity')
    parser.add_argument('--general-data-only', action='store_true', help='Promote scoped contacts, person pricing and category settings')
    parser.add_argument('--runtime-adapters-only', action='store_true', help='Promote audited notification/mail/fingerprint/address adapters without activating schedules')
    parser.add_argument('--inventory-web-only', action='store_true', help='Promote shop-scoped original inventory portal without changing local account roles')
    parser.add_argument('--business-only', action='store_true', help='Promote projects, goals and followup contracts with private project media')
    parser.add_argument('--connection-warmup-only', action='store_true', help='Promote only central connection startup and request diagnostics')
    parser.add_argument('--session-schema-only', action='store_true', help='Promote only the central session idle-policy migration, without executing it')
    parser.add_argument('--sessions-only', action='store_true', help='Promote only central session expiry, renewal and identity routes')
    args = parser.parse_args()
    manifest = json.loads(args.release.read_text(encoding='utf-8'))
    release = validate_manifest(manifest)
    revision = git('rev-parse', 'HEAD').decode().strip()
    limited = None
    scopes = [args.only_migrations, args.employee_media_only, args.imported_media_only, args.sales_reads_only,
              args.sales_operations_only, args.customer_support_images_only, args.boxes_only, args.inventory_only,
              args.products_only, args.purchases_only, args.checks_only, args.reports_only, args.maintenance_only,
              args.finance_only, args.inventory_extras_only, args.inventory_files_only, args.business_only, args.shared_statement_only, args.customer_support_media_only, args.general_data_only, args.runtime_adapters_only, args.inventory_web_only, args.connection_warmup_only, args.session_schema_only, args.sessions_only]
    if any(scopes):
        if not args.employee_completion or sum(scopes) != 1:
            raise ValueError('single_completion_scope_required')
        if args.session_schema_only:
            limited={'database/platform-migrations/2026_12_10_120000_add_platform_session_idle_policy.php'}
        elif args.sessions_only:
            limited={'app/Services/Platform/CentralIdentity.php','app/Services/Platform/StoreIdentity.php',
                     'app/Models/Platform/PlatformSession.php','app/Http/Controllers/Platform/PlatformIdentityController.php',
                     'routes/platform_api.php'}
        elif args.connection_warmup_only:
            limited={'app/Tenancy/PlatformConnectionWarmup.php','app/Tenancy/TenantRuntime.php',
                     'app/Http/Middleware/PlatformApiBoundary.php'}
        elif args.customer_support_media_only:
            limited={'app/Services/Storefront/SupportEngagement.php','app/Services/Storefront/CustomerSupport.php',
                     'app/Services/Storefront/CustomerImages.php','app/Services/Platform/CustomerSupportImages.php',
                     'app/Services/Support/SupportMessageManager.php','app/Http/Controllers/API/PlatformSupportController.php',
                     'app/Http/Controllers/Platform/CustomerSupportController.php','app/Http/Controllers/Platform/CustomerImagesController.php',
                     'app/Http/Middleware/EnsureApplicationMode.php','app/Http/Middleware/PlatformApiBoundary.php',
                     'routes/api.php','routes/platform_api.php'}
        elif args.shared_statement_only:
            limited={'app/Services/Platform/SharedDebtStatement.php','app/Services/Platform/FinanceWorkspace.php',
                     'app/Http/Controllers/API/DebtLedger.php','app/Http/Controllers/DebtLedgerShareWebController.php',
                     'app/Http/Middleware/EnsureApplicationMode.php','resources/views/debt-ledger/public-share.blade.php',
                     'resources/views/debt-ledger/public-share-summary.blade.php'}
        elif args.general_data_only:
            limited={'app/Services/Platform/NotesWorkspace.php','app/Http/Controllers/API/NotesController.php','app/Services/MediaUploadService.php','app/Services/Platform/GeneralDataWorkspace.php','app/Services/Platform/EmployeeOperationsWorkspace.php',
                     'app/Services/Platform/EmployeePrivateMedia.php','app/Http/Controllers/API/CategoryController.php',
                     'app/Tenancy/TenantRuntime.php'}
        elif args.runtime_adapters_only:
            limited={'app/Http/Controllers/Platform/FingerprintIngressController.php','app/Http/Controllers/API/FingerprintPushController.php',
                     'app/Http/Middleware/PlatformApiBoundary.php','app/Support/AdmsDebugLogger.php',
                     'app/Services/EmployeeTasks/EmployeeTaskReminderService.php','app/Tenancy/Runtime/NotificationMailOutbox.php',
                     'app/Tenancy/Runtime/ScheduledNotificationCommands.php','app/Tenancy/Runtime/TaskCatalog.php',
                     'app/Tenancy/Runtime/TaskHandlers.php','app/Tenancy/Runtime/TaskRuns.php','app/Tenancy/Runtime/IntegrationConnections.php',
                     'app/Tenancy/Runtime/OwnedShiplyGateway.php','app/Tenancy/Runtime/ShiplyStatusPoll.php',
                     'app/Services/ShiplyService.php','app/Services/Platform/SalesOperationsWorkspace.php','config/platform_runtime.php',
                     'database/platform-migrations/2026_12_02_000002_create_platform_provider_calls.php',
                     'routes/platform_api.php','database/migrations/2026_12_02_000001_create_platform_mail_outbox_table.php'}
        elif args.inventory_web_only:
            limited={'app/Services/Platform/InventoryWebScope.php','app/Http/Middleware/InventoryWebParameters.php',
                     'app/Http/Middleware/InventoryWebAccess.php','app/Http/Middleware/EnsureApplicationMode.php',
                     'app/Http/Controllers/InventoryWebController.php','routes/inventory-web.php',
                     'resources/views/inventory-web/login.blade.php','resources/views/inventory-web/index.blade.php'}
        elif args.business_only:
            limited={'app/Services/Platform/BusinessWorkspace.php','app/Services/Platform/EmployeeOperationsWorkspace.php',
                     'app/Services/Platform/EmployeePrivateMedia.php','app/Tenancy/TenantRuntime.php'}
        elif args.inventory_files_only:
            limited={'app/Services/Platform/InventoryWorkspace.php','app/Services/Platform/StockExportFiles.php',
                     'app/Services/Platform/EmployeeOperationsWorkspace.php','app/Http/Controllers/API/Stocks.php',
                     'app/Services/StockImagesZipExportService.php','app/Tenancy/Runtime/TaskHandlers.php'}
        elif args.inventory_extras_only:
            limited={'app/Services/Platform/InventoryWorkspace.php','app/Services/OfferPackageService.php',
                     'app/Http/Controllers/API/Stocks.php'}
        elif args.finance_only:
            limited={'app/Services/Platform/FinanceWorkspace.php','app/Services/Platform/EmployeeOperationsWorkspace.php',
                     'app/Services/Platform/EmployeePrivateMedia.php','app/Services/Platform/ImportedMedia.php',
                     'app/Tenancy/TenantRuntime.php','app/Http/Controllers/API/Assets.php',
                     'app/Http/Controllers/API/DebtLedger.php','app/Http/Controllers/API/ExpensesAPI.php',
                     'app/Http/Controllers/API/Papers.php','app/Http/Controllers/API/Pictures.php'}
        elif args.maintenance_only:
            limited={'app/Services/Platform/MaintenanceWorkspace.php','app/Services/Platform/EmployeeOperationsWorkspace.php',
                     'app/Services/Platform/EmployeePrivateMedia.php','app/Tenancy/TenantRuntime.php',
                     'app/Http/Controllers/API/CommonUse.php','app/Http/Controllers/API/MaintenanceServiceController.php',
                     'app/Services/MaintenanceDailyBoxService.php'}
        elif args.reports_only:
            limited={'app/Services/Platform/ReportsWorkspace.php','app/Services/Platform/EmployeeOperationsWorkspace.php'}
        elif args.checks_only:
            limited={'app/Services/Platform/ChecksWorkspace.php','app/Services/Platform/EmployeeOperationsWorkspace.php',
                     'app/Services/Platform/EmployeePrivateMedia.php','app/Http/Controllers/API/IncomingChecks.php',
                     'app/Http/Controllers/API/OutgoingChecks.php','app/Services/CheckSmsNotificationService.php',
                     'app/Tenancy/TenantRuntime.php'}
        elif args.purchases_only:
            limited={'app/Services/Platform/PurchasesWorkspace.php','app/Services/Platform/EmployeeOperationsWorkspace.php',
                     'app/Services/Platform/EmployeePrivateMedia.php','app/Services/PurchaseAttachmentService.php',
                     'app/Services/PurchaseInvoicePurgeService.php','app/Tenancy/TenantRuntime.php'}
        elif args.products_only:
            limited={'app/Services/Platform/ProductMedia.php','app/Services/Platform/ProductCatalog.php',
                     'app/Services/ProductFormService.php','app/Services/StoreManageItemService.php',
                     'app/Services/Platform/InventoryWorkspace.php','app/Tenancy/TenantRuntime.php',
                     'app/Services/Platform/EmployeePrivateMedia.php','app/Services/Platform/PublicProductImages.php',
                     'app/Http/Controllers/Platform/PublicStoreController.php'}
        elif args.inventory_only:
            limited={'app/Services/Platform/InventoryWorkspace.php','app/Services/Platform/PublicProductImages.php',
                     'app/Services/Platform/EmployeeOperationsWorkspace.php','app/Services/Platform/EmployeePrivateMedia.php'}
        elif args.boxes_only:
            limited={'app/Services/Platform/BoxesWorkspace.php','app/Services/Platform/EmployeeOperationsWorkspace.php'}
        elif args.customer_support_images_only:
            limited={'app/Http/Controllers/API/PlatformSupportController.php','app/Services/Platform/CustomerSupportImages.php',
                     'app/Services/Platform/EmployeePrivateMedia.php','app/Services/Storefront/CustomerImages.php',
                     'app/Services/Support/SupportMessageManager.php','app/Tenancy/TenantRuntime.php'}
        elif args.sales_operations_only:
            limited={'app/Services/Platform/SalesOperationsWorkspace.php','app/Services/Platform/SalesReadWorkspace.php',
                     'app/Services/Platform/EmployeeOperationsWorkspace.php','app/Services/Platform/EmployeePrivateMedia.php',
                     'app/Tenancy/TenantRuntime.php','app/Http/Controllers/API/InstantSales.php',
                     'app/Http/Controllers/API/SalesOrdersController.php','app/Services/SalesOrderFulfillmentService.php',
                     'app/Services/SalesOrderNotesService.php','app/Services/ShiplyService.php',
                     'app/Observers/MetaCatalogHierarchyObserver.php','app/Observers/ProductImageMetaCatalogObserver.php',
                     'app/Observers/ProductMetaCatalogObserver.php','app/Observers/SizeColorMetaCatalogObserver.php'}
        elif args.sales_reads_only:
            limited={'app/Services/Platform/SalesReadWorkspace.php','app/Services/Platform/EmployeeOperationsWorkspace.php',
                     'app/Services/Platform/EmployeeManagementWorkspace.php','app/Services/SalesDailySessionService.php',
                     'app/Tenancy/TenantConnectionManager.php','app/Tenancy/TenantRuntime.php'}
        elif args.imported_media_only:
            limited={'app/Services/Platform/ImportedMedia.php','app/Services/Platform/EmployeePrivateMedia.php',
                     'app/Services/Platform/SafeImportedSvg.php','app/Services/Storefront/PublicStoreProduct.php',
                     'app/Http/Controllers/Platform/PublicStoreController.php'}
        else:
            limited = {'database/migrations/'+name+'.php' for name in EMPLOYEE_MIGRATIONS} if args.only_migrations else {'app/Services/Platform/EmployeePrivateMedia.php'}
    selected = completion_targets(manifest, revision, limited) if args.employee_completion else targets()
    payloads = {name: git('show', revision+':'+name) for name in selected}
    for name, data in payloads.items():
        if (ROOT/name).read_bytes().replace(b'\r\n', b'\n') != data:
            raise ValueError('uncommitted_runtime_source')
    identity = json.load(sys.stdin)
    if identity['username'] != 'u227071417':
        raise ValueError('unexpected_host_account')
    import paramiko
    client = paramiko.SSHClient()
    client.load_host_keys(str(Path.home()/'.ssh/known_hosts'))
    client.set_missing_host_key_policy(paramiko.RejectPolicy())
    try:
        client.connect('147.93.54.40', port=65002, username=identity['username'], password=identity.pop('password'),
                       look_for_keys=False, allow_agent=False, timeout=25, banner_timeout=45, auth_timeout=30)
        client.get_transport().set_keepalive(15)
        with client.open_sftp() as sftp:
            sftp.get_channel().settimeout(45)
            for path in [PRIVATE, PRIVATE+'/shared', PUBLIC, release]:
                if sftp.normalize(path) != path:
                    raise ValueError('linked_staging_scope')
            def read(path):
                with sftp.open(path, 'rb') as stream:
                    return stream.read()
            if json.loads(read(PRIVATE+'/scope.json')) != dict(schema=1, domain=DOMAIN, public_root=PUBLIC):
                raise ValueError('scope_mismatch')
            if json.loads(read(release+'/staging-release.json')) != manifest:
                raise ValueError('release_metadata_changed')
            active = json.loads(read(PRIVATE+'/shared/active-release.json'))
            if active['domain'] != DOMAIN or active['release'] != release.split('/')[-1]:
                raise ValueError('active_release_changed')
            if hashlib.sha256(read(PUBLIC+'/index.php')).hexdigest() != manifest['front_sha256']:
                raise ValueError('public_gate_changed')
            changes = {}
            for name, after in payloads.items():
                # New directories are verified through their closest existing ancestor.
                parent = (release+'/'+name).rsplit('/', 1)[0]
                while True:
                    try:
                        sftp.lstat(parent)
                        break
                    except FileNotFoundError:
                        parent = parent.rsplit('/', 1)[0]
                if sftp.normalize(parent) != parent:
                    raise ValueError('linked_source_ancestor')
                wanted = expected_hash(manifest, name)
                if wanted is None:
                    try:
                        sftp.lstat(release+'/'+name)
                    except FileNotFoundError:
                        before = None
                    else:
                        raise ValueError('unexpected_new_source')
                else:
                    before = inspect(sftp, release+'/'+name, wanted)
                if before != after:
                    changes[name] = (before, after)
            print(json.dumps(dict(preview=True, files=list(changes), database_operations=False, server_writes=False)), flush=True)
            if not args.apply or not changes:
                return
            backup = PRIVATE+'/shared/phase9-code-'+uuid.uuid4().hex
            sftp.mkdir(backup, mode=0o700)
            write_new(sftp, backup+'/manifest-before.json', json.dumps(manifest, indent=2).encode(), 0o600)
            inventory = {}
            for index, (name, (before, after)) in enumerate(changes.items()):
                if before is not None:
                    write_new(sftp, backup+'/'+str(index)+'-before.php', before, 0o600)
                write_new(sftp, backup+'/'+str(index)+'-next.php', after, 0o600)
                inventory[name] = dict(index=index, before_sha256=hashlib.sha256(before).hexdigest() if before else None,
                                       after_sha256=hashlib.sha256(after).hexdigest())
            write_new(sftp, backup+'/files.json', json.dumps(inventory, indent=2).encode(), 0o600)
        for index in range(len(changes)):
            incoming, output, _ = client.exec_command('/opt/alt/php83/usr/bin/php -l '+shlex.quote(backup+'/'+str(index)+'-next.php'))
            incoming.close()
            output.channel.set_combine_stderr(True)
            output.read()
            if output.channel.recv_exit_status() != 0:
                raise ValueError('remote_syntax_failed')
        # Classes/migration first; providers, kernel and routes become visible last.
        ordered = promotion_order(changes)
        with client.open_sftp() as sftp:
            sftp.get_channel().settimeout(45)
            if read(release+'/staging-release.json') != json.dumps(manifest, indent=2).encode():
                # Existing JSON may have different whitespace; compare data instead.
                if json.loads(read(release+'/staging-release.json')) != manifest:
                    raise ValueError('metadata_changed_before_promotion')
            for name in ordered:
                before, _ = changes[name]
                path = release+'/'+name
                missing = []
                parent = path.rsplit('/', 1)[0]
                while parent != release:
                    try:
                        sftp.lstat(parent)
                        break
                    except FileNotFoundError:
                        missing.append(parent)
                        parent = parent.rsplit('/', 1)[0]
                for directory in reversed(missing):
                    sftp.mkdir(directory, mode=0o700)
                inspect(sftp, path, hashlib.sha256(before).hexdigest() if before else None)
                sftp.posix_rename(backup+'/'+str(inventory[name]['index'])+'-next.php', path)
            patch = dict(revision=revision, purpose='employee-completion' if args.employee_completion else 'phase9-runtime-foundation', database_operations=False,
                         files={name: value['after_sha256'] for name, value in inventory.items()})
            manifest.setdefault('runtime_patches', []).append(patch)
            write_new(sftp, backup+'/manifest-next.json', json.dumps(manifest, indent=2).encode(), 0o600)
            sftp.posix_rename(backup+'/manifest-next.json', release+'/staging-release.json')
            for name, value in inventory.items():
                inspect(sftp, release+'/'+name, value['after_sha256'])
        args.release.write_text(json.dumps(manifest, indent=2), encoding='utf-8')
        print(json.dumps(dict(applied=True, files=len(changes), backup=backup, database_operations=False)))
    finally:
        client.close()


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        # Provider/connection exceptions must never expose credentials.
        print(json.dumps(dict(error='phase9_code_update_failed', type=type(error).__name__)))
        sys.exit(3)
