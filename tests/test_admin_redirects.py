"""後台登入導向回歸測試（[#37]）；使用隔離網站、資料庫與 Session。"""
import re
import shutil
import time
import unittest
from http.cookiejar import CookieJar
from urllib.error import HTTPError
from urllib.parse import urljoin
from urllib.request import HTTPCookieProcessor, Request, build_opener

import test_print_and_comments as f


class TestAdminRedirects(unittest.TestCase):
    ADMIN_PAGES = (
        'users.php',
        'ledgers.php',
        'audit_log.php',
        'category_management.php',
        'archived_ledgers.php',
        'orphaned_ledgers.php',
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

    @staticmethod
    def new_client():
        return build_opener(f.NoRedirect(), HTTPCookieProcessor(CookieJar()))

    @staticmethod
    def request(opener, url):
        try:
            response = opener.open(Request(url), timeout=5)
        except HTTPError as exc:
            response = exc
        with response:
            return response.status, response.headers, response.read().decode('utf-8')

    def assert_login_form(self, response):
        status, _, body = response
        self.assertEqual(status, 200)
        self.assertIn('action="./login.php"', body)
        self.assertIn('name="username"', body)
        self.assertIn('name="password"', body)

    def assert_login_redirect(self, opener, path, expected_location, follow=False):
        request_url = self.fixture.base + path
        status, headers, _ = self.request(opener, request_url)
        self.assertEqual(status, 302)
        location = headers.get('Location', '')
        self.assertEqual(location, expected_location)
        resolved = urljoin(request_url, location)
        self.assertEqual(resolved, self.fixture.base + '/login.php')
        if follow:
            self.assert_login_form(self.request(self.new_client(), resolved))
        return resolved

    def test_anonymous_admin_pages_resolve_to_root_login(self):
        for page in self.ADMIN_PAGES:
            with self.subTest(page=page):
                self.assert_login_redirect(
                    self.new_client(), '/admin/' + page, '../login.php', follow=True
                )

    def test_non_admin_admin_pages_resolve_to_root_login(self):
        with self.fixture.connect() as db:
            db.execute("UPDATE users SET role='member' WHERE id=?", (self.uid,))
        for page in self.ADMIN_PAGES:
            with self.subTest(page=page):
                self.assert_login_redirect(
                    self.fixture.opener, '/admin/' + page, '../login.php'
                )

    def test_root_login_redirect_is_unchanged(self):
        self.assert_login_redirect(
            self.new_client(), '/dashboard.php', './login.php', follow=True
        )

    def test_idle_admin_session_resolves_to_root_login(self):
        session_ids = [
            cookie.value
            for handler in self.fixture.opener.handlers
            if hasattr(handler, 'cookiejar')
            for cookie in handler.cookiejar
            if cookie.name == 'cookies_accounting'
        ]
        self.assertEqual(len(session_ids), 1)
        session_dir = self.root / 'sessions'
        session_file = session_dir / ('sess_' + session_ids[0])
        self.assertTrue(session_file.is_file())
        self.assertEqual(list(session_dir.glob('sess_*')), [session_file])

        serialized = session_file.read_text(encoding='utf-8')
        self.assertEqual(serialized.count('last_activity|i:'), 1)
        expired = int(time.time()) - 1801
        updated, replacements = re.subn(
            r'last_activity\|i:\d+;',
            f'last_activity|i:{expired};',
            serialized,
            count=1,
        )
        self.assertEqual(replacements, 1)
        session_file.write_text(updated, encoding='utf-8')

        self.assert_login_redirect(
            self.fixture.opener, '/admin/users.php', '../login.php', follow=True
        )


if __name__ == '__main__':
    unittest.main(verbosity=2)
