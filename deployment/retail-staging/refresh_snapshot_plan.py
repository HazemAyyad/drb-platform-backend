"""Prepare the final Doctor Bike refresh without importing or touching a database.

The active tenant stays intact. Apply requires a separately claimed empty target;
this artifact is a review gate, never authorization to overwrite the active DB.
"""
import argparse
from datetime import datetime,timezone
import hashlib
import json
from pathlib import Path
import re
import subprocess
import sys
from snapshot_sql import prepare

STORE='11111111-1111-4111-8111-111111111111'
ACTIVE='u227071417_rp_drbike_new'
FORBIDDEN={'u227071417_dr_bike','u227071417_rp_central','u227071417_rp_tamayoz','u227071417_rp_bike',ACTIVE}
# Platform-owned data is exported separately from its OWN current tenant, never
# injected blindly into source ERP rows. Person/product ID collisions halt merge.
OVERLAY_TABLES=['online_store_listings','online_store_media_presentations','online_store_categories',
'online_store_category_listing','online_store_customer_support_requests','online_store_customer_images',
'online_store_customer_cart_lines','online_store_customer_address_requests','online_store_customer_cancellations',
'online_store_customer_review_requests','online_store_engagement_receipts','online_store_customer_cart_merges']
STALE_TABLES=['personal_access_tokens','online_store_customer_sessions','online_store_customer_recovery',
'online_store_customer_recovery_outbox','jobs','failed_jobs','sessions','admin_device_tokens','notification_device_sounds']
ARCHIVE_TABLES=['employee_operation_requests','employee_push_outbox','employee_identity_outbox','platform_mail_outbox']
RECONCILE_TABLES=['social_contacts','social_conversations','social_messages','notification_sounds','notification_policies',
'notification_templates','notification_policy_audits']

def build(before,after,target):
 if not re.fullmatch(r'u227071417_rp_[a-z0-9_]{1,30}',target) or target in FORBIDDEN:
  raise ValueError('independent_empty_refresh_database_required')
 if after.get('purpose')!='quarantined_legacy_snapshot' or not re.fullmatch('[a-f0-9]{64}',after.get('source_sha256','')):
  raise ValueError('validated_source_manifest_required')
 if before.get('source_sha256')==after['source_sha256']: raise ValueError('latest_source_must_differ')
 old=before['tables'];new=after['tables']
 for required in ['users','products','customers','sellers','sales_orders','employee_details','migrations']:
  if required not in new: raise ValueError('incomplete_erp_source')
 changes=[]
 for name in sorted(set(old)|set(new)):
  left=old.get(name,{});right=new.get(name,{})
  if left!=right:
   changes.append(dict(table=name,before_rows=left.get('rows'),after_rows=right.get('rows'),
    row_delta=right.get('rows',0)-left.get('rows',0),schema_changed=left.get('columns')!=right.get('columns'),
    numeric_before=left.get('numeric_sums',{}),numeric_after=right.get('numeric_sums',{})))
 return dict(schema=1,purpose='reviewed_final_refresh',store_id=STORE,active_database=ACTIVE,target_database=target,
  source_sha256=after['source_sha256'],previous_source_sha256=before['source_sha256'],table_count=after['table_count'],
  source_rows=sum(t['rows'] for t in new.values()),changes=changes,
  preserve_original_owners=[12,70],preserve_original_password_hashes=True,original_server_access=False,
  mutations_performed=False,target_must_be_empty=True,automatic_apply=False,
  preservation=dict(central_identity='Keep the same platform users, memberships, UUIDs and integration bindings.',
   media='Reuse immutable owned tenant media; copy only newly referenced missing files, never download the full archive.',
   branding='Retain platform branding, package IDs and shop names.',
   overlay_tables=OVERLAY_TABLES,stale_sessions_to_revoke=STALE_TABLES,
   archive_without_replay=ARCHIVE_TABLES,reviewed_natural_key_merge=RECONCILE_TABLES,
   filtered_app_settings=['platform_meta_poll_*'],
   pending_outbox_gate='Stop ingestion/dispatch and resolve or explicitly archive pending delivery; never replay old financial receipts against a refreshed snapshot.',
   conflict_gate='Reject platform-created ERP rows or customers whose IDs conflict with the new source. Never replace financial history with an overlay.'),
  gates=['SQL source checksum and accepted statements only','Claimed empty independent target, original database denied',
   'Import and all selected-tenant migrations on the new target only','Compare all source row counts and numeric totals before overlays',
   'Preview identity and platform overlay collisions, then apply only reviewed rows','Keep active database and immutable media available for rollback',
   'Agree stop-entry time and collect final SQL after stopping original input','Switch store/resource pointers under store and runner locks',
   'Revoke stale auth and operations; verify both shops, accounting, inventory and attachments','Build the completed apps, phone acceptance last; no Git push or Play publication'])

def main():
 p=argparse.ArgumentParser(description=__doc__)
 p.add_argument('--source',required=True,type=Path)
 p.add_argument('--previous-manifest',required=True,type=Path)
 p.add_argument('--target-database',required=True)
 p.add_argument('--output-directory',required=True,type=Path)
 args=p.parse_args()
 root=args.output_directory.resolve()
 if root.exists(): raise ValueError('new_private_output_directory_required')
 source=args.source.resolve()
 if not source.is_file() or source.is_symlink() or source.suffix.lower()!='.sql': raise ValueError('regular_sql_source_required')
 # Validation and plan before reserving any target/import action.
 with source.open('rb') as stream: digest=hashlib.file_digest(stream,'sha256').hexdigest()
 root.mkdir(parents=True,exist_ok=False)
 artifact=root/'validated.sql.gz'
 after=prepare(source,artifact,digest)
 before=json.loads(args.previous_manifest.read_text(encoding='utf-8-sig'))
 plan=build(before,after,args.target_database)
 plan['prepared_at']=datetime.now(timezone.utc).isoformat()
 plan['artifact_sha256']=after['gzip_sha256']
 for name,value in [('source-manifest.json',after),('refresh-plan.json',plan)]:
  (root/name).write_text(json.dumps(value,ensure_ascii=False,indent=2),encoding='utf-8')
 print(json.dumps(dict(prepared=True,database_imported=False,source_sha256=digest,source_tables=after['table_count'],source_rows=plan['source_rows'],plan=str(root/'refresh-plan.json'))))
if __name__=='__main__':
 try: main()
 except Exception as error:
  print(json.dumps(dict(error='refresh_preparation_failed',type=type(error).__name__)));sys.exit(3)
