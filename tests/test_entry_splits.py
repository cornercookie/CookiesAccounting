"""Entry splits and monthly/annual target report regressions; run with PHP_BIN."""
import unittest
import urllib.error
import urllib.parse
import urllib.request

import test_print_and_comments as f


class TestEntrySplits(unittest.TestCase):
    def setUp(self):
        Fixture = f.AccountingTest
        self.addCleanup(Fixture.doClassCleanups)
        Fixture.setUpClass()
        with Fixture.connect() as db:
            self.uid = db.execute('SELECT user_id FROM entries WHERE id=1').fetchone()[0]

    def post_multi(self, path, pairs):
        data = urllib.parse.urlencode(pairs + [('csrf_token', f.AccountingTest.csrf)]).encode()
        req = urllib.request.Request(f.AccountingTest.base + path, data=data)
        try:
            resp = f.AccountingTest.opener.open(req, timeout=5)
        except urllib.error.HTTPError as exc:
            resp = exc
        with resp:
            return resp.status, resp.headers, resp.read().decode('utf-8')

    def test_add_entry_with_splits_and_target_report(self):
        pairs = [
            ('amount', '2000'),
            ('currency', 'TWD'),
            ('exchange_rate', '1.0000'),
            ('entry_date', '2026-01-15'),
            ('type', 'expense'),
            ('category_preset', ''),
            ('category', '餐費'),
            ('note', '家庭聚餐'),
            ('split_target[]', '爸'),
            ('split_amount[]', '500'),
            ('split_target[]', '媽'),
            ('split_amount[]', '500'),
            ('split_target[]', '兒子'),
            ('split_amount[]', '500'),
            ('split_target[]', '女兒'),
            ('split_amount[]', '500'),
        ]
        status, headers, _ = self.post_multi('/add_entry.php?ledger_id=1', pairs)
        self.assertEqual(status, 302)
        self.assertIn('success=1', headers.get('Location', ''))

        with f.AccountingTest.connect() as db:
            row = db.execute("SELECT id, amount_cents FROM entries WHERE note='家庭聚餐'").fetchone()
            self.assertIsNotNone(row)
            eid, amt = row
            self.assertEqual(amt, 200000)
            splits = db.execute(
                'SELECT target, amount_cents FROM entry_splits WHERE entry_id=? ORDER BY id',
                (eid,),
            ).fetchall()
        self.assertEqual(splits, [('爸', 50000), ('媽', 50000), ('兒子', 50000), ('女兒', 50000)])

        status, _, body = f.AccountingTest.request('/target_report.php?ledger_id=1&year=2026&type=expense')
        self.assertEqual(status, 200)
        for name in ('爸', '媽', '兒子', '女兒'):
            self.assertIn(name, body)
        self.assertIn('2,000.00', body)
        self.assertIn('500.00', body)

    def test_strict_sum_reconciliation_rejects_mismatch(self):
        pairs = [
            ('amount', '2000'),
            ('currency', 'TWD'),
            ('exchange_rate', '1.0000'),
            ('entry_date', '2026-01-16'),
            ('type', 'expense'),
            ('category_preset', ''),
            ('category', '餐費'),
            ('note', '金額不符測試'),
            ('split_target[]', '爸'),
            ('split_amount[]', '500'),
            ('split_target[]', '媽'),
            ('split_amount[]', '500'),
        ]
        status, _, body = self.post_multi('/add_entry.php?ledger_id=1', pairs)
        self.assertEqual(status, 200)
        self.assertIn('不符', body)
        with f.AccountingTest.connect() as db:
            cnt = db.execute("SELECT COUNT(*) FROM entries WHERE note='金額不符測試'").fetchone()[0]
        self.assertEqual(cnt, 0)

    def test_transfer_rejects_splits(self):
        pairs = [
            ('amount', '1000'),
            ('currency', 'TWD'),
            ('exchange_rate', '1.0000'),
            ('entry_date', '2026-01-17'),
            ('type', 'transfer'),
            ('category_preset', ''),
            ('category', '轉帳'),
            ('note', '轉帳拆帳拒絕測試'),
            ('split_target[]', '爸'),
            ('split_amount[]', '1000'),
        ]
        status, _, body = self.post_multi('/add_entry.php?ledger_id=1', pairs)
        self.assertEqual(status, 200)
        self.assertIn('轉帳記錄不支援對象分攤', body)

    def test_member_edit_splits_limited_to_own_entries(self):
        with f.AccountingTest.connect() as db:
            db.execute("UPDATE ledger_access SET role='member' WHERE ledger_id=1 AND user_id=?", (self.uid,))
            other_id = db.execute(
                "INSERT INTO users(username, password_hash, role) VALUES('split_other', 'x', 'member')"
            ).lastrowid
            foreign_eid = db.execute(
                "INSERT INTO entries(ledger_id,user_id,amount_cents,type,category,entry_date,note,currency,exchange_rate,original_amount_cents)"
                " VALUES(1,?,100000,'expense','餐費','2026-01-20','他人餐費','TWD',10000,100000)",
                (other_id,),
            ).lastrowid
            own_eid = db.execute(
                "INSERT INTO entries(ledger_id,user_id,amount_cents,type,category,entry_date,note,currency,exchange_rate,original_amount_cents)"
                " VALUES(1,?,100000,'expense','餐費','2026-01-20','自己餐費','TWD',10000,100000)",
                (self.uid,),
            ).lastrowid

        # member 編輯他人分攤應被拒
        status, headers, _ = self.post_multi('/edit_splits.php', [
            ('id', str(foreign_eid)),
            ('ledger_id', '1'),
            ('split_target[]', '爸'),
            ('split_amount[]', '1000'),
        ])
        self.assertEqual(status, 302)
        self.assertIn('error=1', headers.get('Location', ''))

        # member 編輯自己分攤應允許
        status, headers, _ = self.post_multi('/edit_splits.php', [
            ('id', str(own_eid)),
            ('ledger_id', '1'),
            ('split_target[]', '爸'),
            ('split_amount[]', '600'),
            ('split_target[]', '媽'),
            ('split_amount[]', '400'),
        ])
        self.assertEqual(status, 302)
        self.assertIn('success=1', headers.get('Location', ''))
        with f.AccountingTest.connect() as db:
            rows = db.execute(
                'SELECT target, amount_cents FROM entry_splits WHERE entry_id=? ORDER BY id',
                (own_eid,),
            ).fetchall()
        self.assertEqual(rows, [('爸', 60000), ('媽', 40000)])

    def test_multi_currency_splits_filter_and_void_exclusion(self):
        # USD 10.00 @ 32.5000 = TWD 325.00，拆成 爸 162.50 + 媽 162.50
        pairs = [
            ('amount', '10'),
            ('currency', 'USD'),
            ('exchange_rate', '32.5000'),
            ('entry_date', '2026-03-10'),
            ('type', 'expense'),
            ('category_preset', ''),
            ('category', '旅遊'),
            ('note', '外幣拆帳測試'),
            ('split_target[]', '爸'),
            ('split_amount[]', '162.50'),
            ('split_target[]', '媽'),
            ('split_amount[]', '162.50'),
        ]
        status, headers, _ = self.post_multi('/add_entry.php?ledger_id=1', pairs)
        self.assertEqual(status, 302)
        self.assertIn('success=1', headers.get('Location', ''))

        # ledger.php 依對象篩選應顯示該筆與對象小計
        status, _, body = f.AccountingTest.request('/ledger.php?ledger_id=1&ym=2026-03&target=' + urllib.parse.quote('爸'))
        self.assertEqual(status, 200)
        self.assertIn('外幣拆帳測試', body)
        self.assertIn('162.50', body)

        # 作廢該筆後，target_report.php 不得再計入
        with f.AccountingTest.connect() as db:
            eid = db.execute("SELECT id FROM entries WHERE note='外幣拆帳測試'").fetchone()[0]
        status, headers, _ = self.post_multi('/delete_entry.php', [
            ('id', str(eid)),
            ('ledger_id', '1'),
            ('ym', '2026-03'),
        ])
        self.assertEqual(status, 302)
        self.assertIn('success=1', headers.get('Location', ''))

        status, _, report_body = f.AccountingTest.request('/target_report.php?ledger_id=1&year=2026&type=expense&category=' + urllib.parse.quote('旅遊'))
        self.assertEqual(status, 200)
        self.assertIn('尚無符合條件的支出記錄', report_body)


if __name__ == '__main__':
    unittest.main(verbosity=2)
