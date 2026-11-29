"""Inventory gap regressions ([#36]); run with PHP_BIN."""
import re
import shutil
import unittest
from urllib.parse import unquote_plus

import test_print_and_comments as f


class TestInventoryGapFixes(unittest.TestCase):
    ADMIN_PAGES = (
        'users.php',
        'ledgers.php',
        'audit_log.php',
        'category_management.php',
        'archived_ledgers.php',
        'orphaned_ledgers.php',
    )
    PRINT_SELECTORS = (
        '.recurring-card',
        'details.unpaired-transfers',
        '.budget-banner',
        '.comment-toggle',
        '.comment-row',
        '.comment-section',
        '.comment-form',
        '.table-wrap form[action="./entry_ack.php"]',
    )

    def setUp(self):
        Fixture = f.AccountingTest
        self.addCleanup(Fixture.doClassCleanups)
        Fixture.setUpClass()
        self.fixture = Fixture
        self.root = Fixture.db.parent.parent
        admin_dir = self.root / 'admin'
        admin_dir.mkdir(exist_ok=True)
        for page in self.ADMIN_PAGES:
            shutil.copyfile(f.ROOT / 'admin' / page, admin_dir / page)
        with Fixture.connect() as db:
            self.uid = db.execute('SELECT user_id FROM entries WHERE id=1').fetchone()[0]

    def post(self, path, fields):
        status, headers, _ = self.fixture.request(
            path, {**fields, 'csrf_token': self.fixture.csrf}
        )
        self.assertEqual(status, 302)
        return unquote_plus(headers.get('Location', ''))

    @staticmethod
    def insert_user(db, username):
        return db.execute(
            "INSERT INTO users(username, password_hash, role) VALUES(?, 'not-a-real-login-hash', 'member')",
            (username,),
        ).lastrowid

    @staticmethod
    def insert_recurring(db, ledger_id, user_id, name):
        return db.execute(
            'INSERT INTO recurring_entries'
            '(ledger_id,user_id,name,amount_cents,type,category,start_date,next_due_date,is_active)'
            " VALUES(?,?,?,500,'expense','其他','2025-02-01','2025-03-01',1)",
            (ledger_id, user_id, name),
        ).lastrowid

    @staticmethod
    def recurring_fields(recurring_id, name='缺口修正後名稱'):
        return {
            'action': 'edit_recurring',
            'recurring_id': str(recurring_id),
            'name': name,
            'amount': '456.78',
            'type': 'expense',
            'category': '餐費',
            'start_date': '2025-02-01',
            'next_due_date': '2025-03-01',
        }

    @staticmethod
    def recurring_snapshot(db, recurring_id):
        return db.execute(
            'SELECT name,amount_cents,type,category,start_date,next_due_date,is_active '
            'FROM recurring_entries WHERE id=?',
            (recurring_id,),
        ).fetchone()

    def test_a1_site_admin_member_can_edit_and_disable_anothers_recurring(self):
        with self.fixture.connect() as db:
            db.execute(
                "UPDATE ledger_access SET role='member' WHERE ledger_id=1 AND user_id=?",
                (self.uid,),
            )
            other = self.insert_user(db, 'gap_a1_creator')
            recurring_id = self.insert_recurring(db, 1, other, '他人重複-A1')

        location = self.post(
            '/ledger.php?ledger_id=1', self.recurring_fields(recurring_id, '站台管理員編輯-A1')
        )
        self.assertIn('success=1', location)
        with self.fixture.connect() as db:
            row = db.execute(
                'SELECT name,amount_cents FROM recurring_entries WHERE id=?', (recurring_id,)
            ).fetchone()
            self.assertEqual(row, ('站台管理員編輯-A1', 45678))

        location = self.post(
            '/ledger.php?ledger_id=1',
            {'action': 'toggle_recurring', 'recurring_id': str(recurring_id)},
        )
        self.assertIn('success=1', location)
        with self.fixture.connect() as db:
            self.assertEqual(
                db.execute('SELECT is_active FROM recurring_entries WHERE id=?', (recurring_id,)).fetchone()[0],
                0,
            )

    def test_a2_plain_member_cannot_edit_or_disable_anothers_recurring(self):
        with self.fixture.connect() as db:
            db.execute("UPDATE users SET role='member' WHERE id=?", (self.uid,))
            db.execute(
                "UPDATE ledger_access SET role='member' WHERE ledger_id=1 AND user_id=?",
                (self.uid,),
            )
            other = self.insert_user(db, 'gap_a2_creator')
            recurring_id = self.insert_recurring(db, 1, other, '他人重複-A2')
            before = self.recurring_snapshot(db, recurring_id)

        location = self.post(
            '/ledger.php?ledger_id=1', self.recurring_fields(recurring_id, '不應寫入-A2')
        )
        self.assertIn('error=1', location)
        self.assertNotIn('success=1', location)
        location = self.post(
            '/ledger.php?ledger_id=1',
            {'action': 'toggle_recurring', 'recurring_id': str(recurring_id)},
        )
        self.assertIn('error=1', location)
        self.assertNotIn('success=1', location)
        with self.fixture.connect() as db:
            self.assertEqual(self.recurring_snapshot(db, recurring_id), before)

    def test_a3_site_admin_without_ledger_access_is_rejected(self):
        with self.fixture.connect() as db:
            other = self.insert_user(db, 'gap_a3_owner')
            ledger_id = db.execute(
                'INSERT INTO ledgers(name,owner_id) VALUES(?,?)', ('無存取列帳本-A3', other)
            ).lastrowid
            db.execute(
                "INSERT INTO ledger_access(ledger_id,user_id,role) VALUES(?,?,'owner')",
                (ledger_id, other),
            )
            recurring_id = self.insert_recurring(db, ledger_id, other, '他人重複-A3')
            before = self.recurring_snapshot(db, recurring_id)

        location = self.post(
            f'/ledger.php?ledger_id={ledger_id}', self.recurring_fields(recurring_id, '不應寫入-A3')
        )
        self.assertIn('ledgers.php?error=1', location)
        with self.fixture.connect() as db:
            self.assertEqual(self.recurring_snapshot(db, recurring_id), before)

    def test_a4_site_admin_viewer_cannot_create_edit_or_disable(self):
        with self.fixture.connect() as db:
            other = self.insert_user(db, 'gap_a4_owner')
            ledger_id = db.execute(
                'INSERT INTO ledgers(name,owner_id) VALUES(?,?)', ('viewer 帳本-A4', other)
            ).lastrowid
            db.execute(
                "INSERT INTO ledger_access(ledger_id,user_id,role) VALUES(?,?,'owner')",
                (ledger_id, other),
            )
            db.execute(
                "INSERT INTO ledger_access(ledger_id,user_id,role) VALUES(?,?,'viewer')",
                (ledger_id, self.uid),
            )
            recurring_id = self.insert_recurring(db, ledger_id, other, '他人重複-A4')
            before = self.recurring_snapshot(db, recurring_id)
            before_count = db.execute(
                'SELECT COUNT(*) FROM recurring_entries WHERE ledger_id=?', (ledger_id,)
            ).fetchone()[0]

        create_fields = {
            'action': 'create_recurring',
            'name': 'viewer 不應建立-A4',
            'amount': '100.00',
            'type': 'expense',
            'category': '其他',
            'start_date': '2025-02-01',
            'next_due_date': '2025-03-01',
        }
        for fields in (
            create_fields,
            self.recurring_fields(recurring_id, 'viewer 不應編輯-A4'),
            {'action': 'toggle_recurring', 'recurring_id': str(recurring_id)},
        ):
            with self.subTest(action=fields['action']):
                location = self.post(f'/ledger.php?ledger_id={ledger_id}', fields)
                self.assertIn('error=1', location)
                self.assertNotIn('success=1', location)
        with self.fixture.connect() as db:
            self.assertEqual(self.recurring_snapshot(db, recurring_id), before)
            self.assertEqual(
                db.execute('SELECT COUNT(*) FROM recurring_entries WHERE ledger_id=?', (ledger_id,)).fetchone()[0],
                before_count,
            )

    @staticmethod
    def money(cents):
        sign = '-' if cents < 0 else ''
        cents = abs(cents)
        return f'{sign}{cents // 100:,}.{cents % 100:02d}'

    @classmethod
    def expected_footer(cls, rows):
        income = sum(row[2] for row in rows if row[1] == 'income')
        expense = sum(row[2] for row in rows if row[1] == 'expense')
        transfer = sum(row[2] for row in rows if row[1] == 'transfer')
        balance = income - expense
        return [
            '+' + cls.money(income),
            '-' + cls.money(expense),
            cls.money(transfer),
            ('+' if balance >= 0 else '') + cls.money(balance),
        ]

    @staticmethod
    def footer_cells(page):
        match = re.search(r'<tfoot>(.*?)</tfoot>', page, re.S)
        if match is None:
            raise AssertionError('report footer missing')
        cells = re.findall(r'<td[^>]*>(.*?)</td>', match.group(1), re.S)
        return [re.sub(r'<[^>]+>', '', cell).strip() for cell in cells]

    def test_b_category_query_failure_keeps_report_totals(self):
        with self.fixture.connect() as db:
            rows = db.execute(
                'SELECT entry_date,type,amount_cents FROM entries WHERE ledger_id=1 AND deleted=0'
            ).fetchall()
        self.assertTrue(rows)
        first_date = min(row[0] for row in rows)
        year = int(first_date[:4])
        month = int(first_date[5:7])
        quarter = (month - 1) // 3 + 1
        year_rows = [row for row in rows if row[0].startswith(f'{year:04d}-')]
        quarter_rows = [
            row for row in year_rows
            if (int(row[0][5:7]) - 1) // 3 + 1 == quarter
        ]
        expected = {
            'yearly_report.php': self.expected_footer(year_rows),
            'quarterly_report.php': self.expected_footer(quarter_rows),
        }
        originals = {}
        try:
            for filename in expected:
                path = self.root / filename
                source = path.read_text(encoding='utf-8')
                self.assertEqual(source.count('FROM entries e'), 1)
                originals[path] = source
                path.write_text(
                    source.replace('FROM entries e', 'FROM entries_category_fault e', 1),
                    encoding='utf-8',
                )

            status, _, yearly = self.fixture.request(
                f'/yearly_report.php?ledger_id=1&year={year}'
            )
            self.assertEqual(status, 200)
            self.assertIn('年度總計', yearly)
            self.assertEqual(self.footer_cells(yearly)[-4:], expected['yearly_report.php'])
            self.assertIn('類別佔比暫時無法載入。', yearly)
            self.assertNotIn('entries_category_fault', yearly)

            status, _, quarterly = self.fixture.request(
                f'/quarterly_report.php?ledger_id=1&year={year}&quarter={quarter}'
            )
            self.assertEqual(status, 200)
            self.assertIn('季度總計', quarterly)
            self.assertEqual(self.footer_cells(quarterly)[-4:], expected['quarterly_report.php'])
            self.assertIn('類別佔比暫時無法載入。', quarterly)
            self.assertNotIn('entries_category_fault', quarterly)
        finally:
            for path, source in originals.items():
                path.write_text(source, encoding='utf-8')

        error_log = (self.root / 'private_data' / 'error.log').read_text(encoding='utf-8')
        self.assertIn('yearly_category_stats failed:', error_log)
        self.assertIn('quarterly_category_stats failed:', error_log)

    @staticmethod
    def print_blocks(source):
        for match in re.finditer(r'@media\s+print\s*\{', source):
            start = match.end() - 1
            depth = 0
            for index in range(start, len(source)):
                if source[index] == '{':
                    depth += 1
                elif source[index] == '}':
                    depth -= 1
                    if depth == 0:
                        yield source[start + 1:index]
                        break

    def hidden_print_selectors(self, source):
        blocks = [
            block for block in self.print_blocks(source)
            if '.side' in block and '.filters' in block and 'display: none !important' in block
        ]
        self.assertEqual(len(blocks), 1)
        selectors = []
        for match in re.finditer(
            r'([^{}]+)\{\s*display:\s*none\s*!important;\s*\}', blocks[0], re.S
        ):
            selectors.extend(selector.strip() for selector in match.group(1).split(','))
        return selectors

    def test_c_print_rules_hide_only_requested_controls(self):
        for filename in ('ledger.php', 'assets/style.css'):
            with self.subTest(filename=filename):
                source = (f.ROOT / filename).read_text(encoding='utf-8')
                selectors = self.hidden_print_selectors(source)
                for selector in self.PRINT_SELECTORS:
                    self.assertIn(selector, selectors)
                self.assertNotIn('.plates', selectors)
                self.assertNotIn('.table-wrap', selectors)

    def test_d_admin_pages_have_one_font_toggle_and_shared_script(self):
        for page in self.ADMIN_PAGES:
            with self.subTest(page=page):
                status, _, body = self.fixture.request('/admin/' + page)
                self.assertEqual(status, 200)
                self.assertEqual(body.count('id="fontSizeToggle"'), 1)
                self.assertIn('../assets/app.js', body)


if __name__ == '__main__':
    unittest.main(verbosity=2)
