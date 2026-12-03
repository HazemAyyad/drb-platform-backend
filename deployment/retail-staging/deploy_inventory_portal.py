"""Batch promote reviewed portal code/assets, avoiding repeated SFTP round trips."""
import argparse
import base64
import hashlib
import json
from pathlib import Path
import shlex
import sys
from deploy_runtime import git,expected_hash,validate_manifest
FILES=['app/Services/Platform/InventoryWebScope.php','app/Http/Middleware/InventoryWebParameters.php','app/Http/Middleware/InventoryWebAccess.php','app/Http/Middleware/EnsureApplicationMode.php','app/Http/Controllers/InventoryWebController.php','routes/inventory-web.php','resources/views/inventory-web/login.blade.php','resources/views/inventory-web/index.blade.php','public/inventory-web/portal.css','public/inventory-web/workflow.css','public/inventory-web/portal.js','app/Services/StockImagesZipExportService.php','app/Tenancy/Runtime/OwnedShiplyGateway.php']
COMPAT_FILES=['app/Services/Platform/GeneralDataWorkspace.php','app/Services/Platform/EmployeePrivateMedia.php','app/Http/Controllers/API/SpecialTasks.php','app/Http/Controllers/API/TaskConversionController.php','app/Http/Controllers/API/SalesSettingsController.php','app/Services/Platform/EmployeeManagementWorkspace.php','app/Tenancy/TenantRuntime.php','app/Http/Controllers/API/EmployeePointsController.php','app/Http/Resources/EmployeePointsLogResource.php','app/Tenancy/Operations/TenantExecution.php','app/Services/Platform/InventoryWebScope.php','app/Services/Platform/SharedDebtStatement.php','app/Services/Platform/BoxesWorkspace.php','app/Http/Controllers/API/Deposits.php']
INTEGRATION_FILES=['app/Services/Platform/ReportsWorkspace.php','app/Http/Controllers/API/AppSettingsController.php','app/Tenancy/Runtime/PushPresentation.php','app/Tenancy/Runtime/PushRegistry.php','app/Tenancy/Runtime/PlatformEmployeeNotificationService.php','app/Http/Controllers/API/AdminNotificationSettingsController.php','app/Services/Platform/NotificationWorkspace.php','app/Http/Controllers/API/SmartHomeController.php', 'app/Services/Platform/SmartHomeWorkspace.php', 'app/Http/Controllers/API/SocialCenterController.php', 'app/Http/Middleware/EnsureApplicationMode.php', 'app/Services/Meta/MetaMessagingService.php', 'app/Services/Platform/EmployeeOperationsWorkspace.php', 'app/Services/Platform/EmployeePrivateMedia.php', 'app/Services/Platform/MetaMedia.php', 'app/Services/Platform/MetaRemoteMedia.php', 'app/Services/Platform/SocialWorkspace.php', 'app/Services/Social/LinkPreviewService.php', 'app/Tenancy/Runtime/IntegrationConnections.php', 'app/Tenancy/Runtime/TaskHandlers.php', 'app/Tenancy/Runtime/OwnedMetaTransport.php', 'app/Tenancy/Runtime/MetaConversationPoll.php', 'app/Tenancy/TenantRuntime.php', 'config/platform_runtime.php', 'routes/api.php']

def main():
 p=argparse.ArgumentParser(description=__doc__);p.add_argument('--release',required=True,type=Path);p.add_argument('--apply',action='store_true');p.add_argument('--employee-compat-only',action='store_true');p.add_argument('--integrations-only',action='store_true');args=p.parse_args()
 if args.employee_compat_only and args.integrations_only: raise ValueError('one_promotion_scope_required')
 manifest=json.loads(args.release.read_text());validate_manifest(manifest)
 payloads={};root=Path(__file__).resolve().parents[2]
 revision=git('rev-parse','HEAD').decode().strip()
 for name in (INTEGRATION_FILES if args.integrations_only else COMPAT_FILES if args.employee_compat_only else FILES):
  data=git('show',revision+':'+name)
  if (root/name).read_bytes().replace(b'\r\n',b'\n')!=data:raise ValueError('commit_reviewed_source_first')
  digest=hashlib.sha256(data).hexdigest();before=expected_hash(manifest,name)
  if before!=digest:payloads[name]=dict(content=base64.b64encode(data).decode(),before=before,after=digest)
 identity=json.load(sys.stdin)
 if identity['username']!='u227071417':raise ValueError('host_account_changed')
 operator=Path(__file__).with_suffix('.php').read_bytes()
 envelope=dict(source=base64.b64encode(operator[5:]).decode(),payload=dict(release=manifest,revision=revision,files=payloads,apply=args.apply,employee_compat_only=args.employee_compat_only,integrations_only=args.integrations_only))
 import paramiko
 client=paramiko.SSHClient();client.load_host_keys(str(Path.home()/'.ssh/known_hosts'));client.set_missing_host_key_policy(paramiko.RejectPolicy())
 try:
  client.connect('147.93.54.40',port=65002,username=identity['username'],password=identity.pop('password'),look_for_keys=False,allow_agent=False,timeout=25)
  client.get_transport().set_keepalive(15)
  code="$envelope=json_decode(stream_get_contents(STDIN),true,128,JSON_THROW_ON_ERROR);eval(base64_decode($envelope['source'],true));"
  incoming,out,err=client.exec_command('/opt/alt/php83/usr/bin/php -d display_errors=0 -r '+shlex.quote(code),timeout=120)
  incoming.write(json.dumps(envelope));incoming.flush();incoming.channel.shutdown_write()
  raw=out.read();err.read();status=out.channel.recv_exit_status();report=json.loads(raw)
  if status==0 and args.apply and 'release' in report:
   args.release.write_text(json.dumps(report.pop('release'),indent=2),encoding='utf-8')
  print(json.dumps(report));sys.exit(status)
 finally:client.close()
if __name__=='__main__':
 try:main()
 except Exception as error:print(json.dumps(dict(error='portal_code_operator_failed',type=type(error).__name__)));sys.exit(3)
