import json
from pathlib import Path
import subprocess
import unittest


class RefreshMergeConflictTest(unittest.TestCase):
    def run_merge(self, table, old, incoming):
        root = Path(__file__).parent
        code = "define('RP_LIBRARY_ONLY',true);require '"+(root/'refresh_overlay_preview.php').as_posix()+"';define('RF_LIBRARY_ONLY',true);require '"+(root/'refresh_merge.php').as_posix()+"';"
        code += "$a=json_decode(stream_get_contents(STDIN),true);try{echo json_encode(rfUnion($a['table'],$a['old'],$a['incoming']));}catch(Throwable $e){echo json_encode(['error'=>$e->getMessage()]);}"
        result = subprocess.run(['C:/laragon/bin/php/php-8.3.33-Win32-vs16-x64/php.exe','-r',code],
                                input=json.dumps(dict(table=table, old=old, incoming=incoming)), text=True, capture_output=True)
        self.assertEqual(0,result.returncode,result.stderr)
        return json.loads(result.stdout)

    def test_provider_identity_collision_cannot_overwrite_another_contact(self):
        before = dict(id=1,channel='facebook',external_id='old-person',updated_at='2026-12-01')
        incoming = dict(before,external_id='other-person')
        self.assertEqual({'error':'merge_row_identity_collision'},self.run_merge('social_contacts',[before],[incoming]))

    def test_same_provider_contact_under_different_ids_requires_reconciliation(self):
        before = dict(id=1,channel='facebook',external_id='person')
        self.assertEqual({'error':'merge_natural_key_collision'},self.run_merge('social_contacts',[before],[dict(before,id=2)]))

    def test_newer_incoming_metadata_is_preserved(self):
        before = dict(id=1,channel='facebook',external_id='person',name='Before',updated_at='2026-12-01')
        self.assertEqual([],self.run_merge('social_contacts',[before],[dict(before,name='After',updated_at='2026-12-03')]))

    def test_message_id_cannot_hide_changed_message_content(self):
        before = dict(id=1,channel='facebook',social_conversation_id=1,social_contact_id=1,meta_message_id='message',client_message_id=None,body='Original')
        self.assertEqual({'error':'merge_existing_content_conflict'},self.run_merge('social_messages',[before],[dict(before,body='Other')]))

    def test_extra_event_is_inserted_once_and_equal_event_is_not_replayed(self):
        row = dict(id='one',event_type='view')
        self.assertEqual([],self.run_merge('online_store_engagement_receipts',[row],[row]))
        self.assertEqual([dict(table='online_store_engagement_receipts',before=None,after=row)],self.run_merge('online_store_engagement_receipts',[row],[]))

    def test_messages_without_provider_ids_remain_distinct(self):
        first = dict(id=1,channel='facebook',social_conversation_id=1,social_contact_id=1,meta_message_id=None,client_message_id=None,body='First')
        second = dict(first,id=2,body='Second')
        self.assertEqual([],self.run_merge('social_messages',[first,second],[first,second]))


if __name__ == '__main__':
    unittest.main()
