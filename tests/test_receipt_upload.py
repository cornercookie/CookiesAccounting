"""Receipt upload HTTP regressions ([#38]); run with PHP_BIN."""
import base64
import html
import os
from pathlib import Path
import re
import secrets
import tempfile
import unittest
import urllib.error
import urllib.parse
import urllib.request

import test_print_and_comments as f


PNG_A = base64.b64decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC'
)
PNG_B = base64.b64decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGNgYPgPAAEDAQAIicLsAAAAAElFTkSuQmCC'
)
UPLOAD_ERROR = '收據上傳失敗：僅允許 JPEG / PNG / WebP，且檔案大小不得超過 5MB。'
RECEIPT_PATH = r'private_data/uploads/[0-9a-f]{32}\.png'


def raw_request(opener, path, data=None, method=None, content_type=None, headers=None):
    request_headers = dict(headers or {})
    if content_type is not None:
        request_headers['Content-Type'] = content_type
    request = urllib.request.Request(
        f.AccountingTest.base + path,
        data=data,
        headers=request_headers,
        method=method,
    )
    try:
        response = opener.open(request, timeout=10)
    except urllib.error.HTTPError as exc:
        response = exc
    with response:
        return response.status, response.headers, response.read()


def posted_file(fields, key, name, mime, data):
    boundary = secrets.token_hex(16)
    parts = [
        f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode()
        for k, v in fields.items()
    ]
    parts += [
        f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"; filename="{name}"\r\nContent-Type: {mime}\r\n\r\n'.encode(),
        data,
        f'\r\n--{boundary}--\r\n'.encode(),
    ]
    return b''.join(parts), f'multipart/form-data; boundary={boundary}'


class TestReceiptUpload(unittest.TestCase):
    def setUp(self):
        Fixture = f.AccountingTest
        self.addCleanup(Fixture.doClassCleanups)
        # fileinfo is an application prerequisite. Load the extension bundled
        # with PHP_BIN only for this disposable server, without editing php.ini.
        with tempfile.TemporaryDirectory(
            dir=os.environ.get('HERMES_TEST_TMP') or None
        ) as scan_dir:
            Path(scan_dir, 'fileinfo.ini').write_text('extension=fileinfo\n', encoding='ascii')
            previous_scan = os.environ.get('PHP_INI_SCAN_DIR')
            os.environ['PHP_INI_SCAN_DIR'] = scan_dir + (
                os.pathsep + previous_scan if previous_scan else ''
            )
            try:
                Fixture.setUpClass()
            finally:
                if previous_scan is None:
                    os.environ.pop('PHP_INI_SCAN_DIR', None)
                else:
                    os.environ['PHP_INI_SCAN_DIR'] = previous_scan
        self.fixture = Fixture
        self.root = Fixture.db.parent.parent
        self.upload_dir = self.root / 'private_data' / 'uploads'

    def entry_fields(self, note, amount='12.34'):
        return {
            'csrf_token': self.fixture.csrf,
            'type': 'expense',
            'currency': 'TWD',
            'exchange_rate': '1.0000',
            'amount': amount,
            'entry_date': '2025-02-18',
            'category_preset': '__custom__',
            'category': '收據回歸測試',
            'note': note,
        }

    def post_receipt(self, path, note, filename, data, mime='image/png', amount='12.34'):
        body, content_type = posted_file(
            self.entry_fields(note, amount), 'receipt', filename, mime, data
        )
        return raw_request(
            self.fixture.opener,
            path,
            data=body,
            method='POST',
            content_type=content_type,
        )

    def create_entry(self, note, image=PNG_A, filename='original-r1.png'):
        status, headers, _ = self.post_receipt(
            '/add_entry.php?ledger_id=1', note, filename, image
        )
        self.assertEqual(status, 302)
        self.assertIn('success=1', headers.get('Location', ''))
        with self.fixture.connect() as db:
            rows = db.execute(
                'SELECT id,receipt_path FROM entries WHERE note=?', (note,)
            ).fetchall()
        self.assertEqual(len(rows), 1)
        return rows[0]

    def upload_names(self):
        if not self.upload_dir.is_dir():
            return set()
        return {path.name for path in self.upload_dir.iterdir()}

    def assert_rejected_without_side_effects(self, note, response, before_count, before_uploads):
        status, headers, body = response
        self.assertEqual(status, 200)
        self.assertIsNone(headers.get('Location'))
        self.assertIn(UPLOAD_ERROR, body.decode('utf-8'))
        with self.fixture.connect() as db:
            self.assertEqual(
                db.execute('SELECT COUNT(*) FROM entries').fetchone()[0], before_count
            )
            self.assertEqual(
                db.execute('SELECT COUNT(*) FROM entries WHERE note=?', (note,)).fetchone()[0],
                0,
            )
        self.assertEqual(self.upload_names(), before_uploads)

    def test_r1_valid_png_thumbnail_and_protected_read(self):
        status, _, body = raw_request(self.fixture.opener, '/add_entry.php?ledger_id=1')
        self.assertEqual(status, 200)
        page = body.decode('utf-8')
        form = re.search(
            r'<form\b[^>]*action="\./add_entry\.php\?ledger_id=1"[^>]*>', page
        )
        self.assertIsNotNone(form)
        self.assertIn('method="POST"', form.group(0))
        self.assertIn('enctype="multipart/form-data"', form.group(0))
        receipt_input = re.search(r'<input\b(?=[^>]*\bid="receipt")[^>]*>', page)
        self.assertIsNotNone(receipt_input)
        self.assertIn('type="file"', receipt_input.group(0))
        self.assertIn('name="receipt"', receipt_input.group(0))
        self.assertIn('accept="image/jpeg,image/png,image/webp"', receipt_input.group(0))
        label = re.search(r'<label\b[^>]*\bfor="receipt"[^>]*>(.*?)</label>', page, re.S)
        self.assertIsNotNone(label)
        self.assertIn('選填', html.unescape(label.group(1)))

        entry_id, receipt_path = self.create_entry('R1-有效收據')
        self.assertIsNotNone(re.fullmatch(RECEIPT_PATH, receipt_path))
        self.assertNotIn('original-r1.png', receipt_path)
        receipt_file = self.root / receipt_path
        self.assertTrue(receipt_file.is_file())
        self.assertEqual(receipt_file.read_bytes(), PNG_A)

        status, _, body = raw_request(
            self.fixture.opener, '/ledger.php?ledger_id=1&ym=2025-02'
        )
        self.assertEqual(status, 200)
        thumb = re.search(
            rb'<a href="([^"]*view_receipt\.php\?id='
            + str(entry_id).encode()
            + rb'[^"]*)" class="receipt-thumb"',
            body,
        )
        self.assertIsNotNone(thumb)
        href = html.unescape(thumb.group(1).decode())
        self.assertEqual(href, f'./view_receipt.php?id={entry_id}&mode=inline')

        status, headers, body = raw_request(
            self.fixture.opener, f'/view_receipt.php?id={entry_id}&mode=inline'
        )
        self.assertEqual(status, 200)
        self.assertEqual(headers.get_content_type(), 'image/png')
        self.assertEqual(
            headers.get('Content-Disposition'),
            f'inline; filename="receipt-{entry_id}.png"',
        )
        self.assertEqual(body, PNG_A)

        status, headers, _ = raw_request(
            self.fixture.opener, f'/view_receipt.php?id={entry_id}&mode=download'
        )
        self.assertEqual(status, 200)
        self.assertEqual(
            headers.get('Content-Disposition'),
            f'attachment; filename="receipt-{entry_id}.png"',
        )

    def test_r2_fake_png_is_rejected_without_side_effects(self):
        note = 'R2-偽裝圖片'
        with self.fixture.connect() as db:
            before_count = db.execute('SELECT COUNT(*) FROM entries').fetchone()[0]
        before_uploads = self.upload_names()
        response = self.post_receipt(
            '/add_entry.php?ledger_id=1',
            note,
            'fake.png',
            b'This is plain text, not a PNG image.',
        )
        self.assert_rejected_without_side_effects(
            note, response, before_count, before_uploads
        )

    def test_r3_oversized_png_is_rejected_without_side_effects(self):
        note = 'R3-超過五MB'
        oversized = PNG_A + b'\0' * (5 * 1024 * 1024)
        self.assertGreater(len(oversized), 5 * 1024 * 1024)
        with self.fixture.connect() as db:
            before_count = db.execute('SELECT COUNT(*) FROM entries').fetchone()[0]
        before_uploads = self.upload_names()
        response = self.post_receipt(
            '/add_entry.php?ledger_id=1', note, 'too-large.png', oversized
        )
        self.assert_rejected_without_side_effects(
            note, response, before_count, before_uploads
        )

    def test_r4_idor_and_anonymous_reads_are_denied(self):
        entry_id, _ = self.create_entry('R4-收據權限', filename='original-r4.png')
        with self.fixture.connect() as db:
            user_id = db.execute(
                'SELECT user_id FROM entries WHERE id=?', (entry_id,)
            ).fetchone()[0]
            db.execute(
                'DELETE FROM ledger_access WHERE ledger_id=1 AND user_id=?', (user_id,)
            )

        path = f'/view_receipt.php?id={entry_id}&mode=inline'
        status, _, body = raw_request(self.fixture.opener, path)
        self.assertEqual(status, 403)
        self.assertEqual(body.decode('utf-8'), '無權存取此收據。')
        self.assertNotIn(PNG_A, body)

        anonymous = urllib.request.build_opener(f.NoRedirect())
        status, headers, body = raw_request(anonymous, path)
        self.assertEqual(status, 302)
        self.assertEqual(headers.get('Location'), './login.php')
        self.assertNotIn(PNG_A, body)
        login_url = urllib.parse.urljoin(self.fixture.base + path, headers['Location'])
        self.assertEqual(login_url, self.fixture.base + '/login.php')
        status, _, body = raw_request(anonymous, '/login.php')
        self.assertEqual(status, 200)
        login_page = body.decode('utf-8')
        self.assertIn('action="./login.php"', login_page)
        self.assertIn('name="username"', login_page)
        self.assertIn('name="password"', login_page)

    def test_r6_edit_replaces_receipt_on_the_same_entry(self):
        entry_id, old_path = self.create_entry('R6-更換收據', filename='original-r6.png')
        with self.fixture.connect() as db:
            before_count = db.execute('SELECT COUNT(*) FROM entries').fetchone()[0]

        status, headers, _ = self.post_receipt(
            f'/edit_entry.php?ledger_id=1&id={entry_id}',
            'R6-更換收據',
            'replacement-r6.png',
            PNG_B,
            amount='23.45',
        )
        self.assertEqual(status, 302)
        self.assertIn('success=1', headers.get('Location', ''))
        with self.fixture.connect() as db:
            self.assertEqual(
                db.execute('SELECT COUNT(*) FROM entries').fetchone()[0], before_count
            )
            new_path = db.execute(
                'SELECT receipt_path FROM entries WHERE id=?', (entry_id,)
            ).fetchone()[0]
        self.assertIsNotNone(re.fullmatch(RECEIPT_PATH, new_path))
        self.assertNotEqual(new_path, old_path)
        self.assertEqual((self.root / new_path).read_bytes(), PNG_B)

        status, headers, body = raw_request(
            self.fixture.opener, f'/view_receipt.php?id={entry_id}&mode=inline'
        )
        self.assertEqual(status, 200)
        self.assertEqual(headers.get_content_type(), 'image/png')
        self.assertEqual(body, PNG_B)
        self.assertNotEqual(body, PNG_A)


# R5 is an Apache deployment check: private_data/.htaccess must return 403 for
# direct upload URLs. PHP's built-in server does not apply .htaccess, so this
# file intentionally adds no R5 request or assertion; tests/apache_smoke.py
# retains the existing direct-private-path probe without modification.


if __name__ == '__main__':
    unittest.main(verbosity=2)
