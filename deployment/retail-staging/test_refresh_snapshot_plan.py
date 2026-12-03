import copy
import unittest
import refresh_snapshot_plan as refresh
class FinalRefreshPlanTest(unittest.TestCase):
 def manifest(self,digest):
  return dict(purpose='quarantined_legacy_snapshot',source_sha256=digest*64,table_count=7,tables={name:dict(rows=1,columns=['id'],numeric_sums={'id':'1'}) for name in ['users','products','customers','sellers','sales_orders','employee_details','migrations']})
 def test_only_an_independent_empty_target_can_be_prepared(self):
  old=self.manifest('a');new=self.manifest('b')
  for target in [*refresh.FORBIDDEN,'original','u227071417_dr_bike; DROP','u227071417_rp_../x']:
   with self.subTest(target=target),self.assertRaises(ValueError): refresh.build(old,new,target)
  plan=refresh.build(old,new,'u227071417_rp_drbike_next')
  self.assertFalse(plan['mutations_performed']);self.assertFalse(plan['automatic_apply']);self.assertEqual([12,70],plan['preserve_original_owners'])
 def test_latest_delta_and_numeric_totals_are_visible_without_mutation(self):
  old=self.manifest('a');new=self.manifest('b');new['tables']['sales_orders']['rows']=3;new['tables']['sales_orders']['numeric_sums']['total']='500.25'
  untouched=copy.deepcopy(new)
  plan=refresh.build(old,new,'u227071417_rp_drbike_next')
  self.assertEqual(1,len(plan['changes']));self.assertEqual(2,plan['changes'][0]['row_delta']);self.assertEqual('500.25',plan['changes'][0]['numeric_after']['total']);self.assertEqual(untouched,new)
 def test_old_or_incomplete_dump_is_not_a_final_refresh(self):
  old=self.manifest('a');new=self.manifest('a')
  with self.assertRaises(ValueError):refresh.build(old,new,'u227071417_rp_drbike_next')
  new=self.manifest('b');del new['tables']['products']
  with self.assertRaises(ValueError):refresh.build(old,new,'u227071417_rp_drbike_next')
 def test_old_operation_receipts_are_archived_and_provider_state_is_reconciled(self):
  plan=refresh.build(self.manifest('a'),self.manifest('b'),'u227071417_rp_drbike_next')['preservation']
  self.assertNotIn('employee_operation_requests',plan['overlay_tables'])
  self.assertIn('employee_operation_requests',plan['archive_without_replay'])
  self.assertIn('social_messages',plan['reviewed_natural_key_merge'])
  self.assertIn('admin_device_tokens',plan['stale_sessions_to_revoke'])
