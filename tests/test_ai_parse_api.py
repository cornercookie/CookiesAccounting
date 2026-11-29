"""AI parse endpoint HTTP regressions ([#38]); run with PHP_BIN."""
import json
import unittest
import urllib.error
import urllib.request

import test_print_and_comments as f


P8_SKIP_REASON = (
    'P8：fixture 的 GEMINI_API_KEY 為空，ai_parse.php:49-54 會先回 500；'
    '在不設定真實金鑰且不呼叫外部 Gemini 的條件下，無法到達 '
    'ai_parse.php:56-85 的速率限制，故不可驗證第 21 次呼叫為 429。'
)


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


def json_body(text):
    return json.dumps({'text': text}, ensure_ascii=False).encode('utf-8')


class TestAiParseApi(unittest.TestCase):
    def setUp(self):
        Fixture = f.AccountingTest
        self.addCleanup(Fixture.doClassCleanups)
        Fixture.setUpClass()
        self.fixture = Fixture

    def post_json(self, text, opener=None, csrf=None):
        headers = {}
        if csrf is not None:
            headers['X-CSRF-Token'] = csrf
        return raw_request(
            opener or self.fixture.opener,
            '/ai_parse.php',
            data=json_body(text),
            method='POST',
            content_type='application/json',
            headers=headers,
        )

    def test_p1_to_p7_in_order_with_no_entry_creation(self):
        with self.fixture.connect() as db:
            entries_before = db.execute('SELECT COUNT(*) FROM entries').fetchone()[0]
        valid_text = '今天中午吃麵 120 元'

        with self.subTest(case='P1 anonymous POST redirects before JSON handling'):
            anonymous = urllib.request.build_opener(f.NoRedirect())
            status, headers, body = self.post_json(valid_text, opener=anonymous)
            self.assertEqual(status, 302)
            self.assertEqual(headers.get('Location'), './login.php')
            try:
                payload = json.loads(body)
            except (json.JSONDecodeError, UnicodeDecodeError):
                payload = None
            self.assertFalse(isinstance(payload, dict) and payload.get('ok') is True)

        for label, csrf in (
            ('P2 missing CSRF', None),
            ('P2 incorrect CSRF', 'definitely-wrong-csrf-token'),
        ):
            with self.subTest(case=label):
                status, _, body = self.post_json(valid_text, csrf=csrf)
                self.assertEqual(status, 403)
                self.assertEqual(
                    json.loads(body),
                    {'ok': False, 'error': 'CSRF 驗證失敗，請重新操作。'},
                )

        with self.subTest(case='P3 GET with valid CSRF is rejected'):
            status, headers, body = raw_request(
                self.fixture.opener,
                '/ai_parse.php',
                method='GET',
                headers={'X-CSRF-Token': self.fixture.csrf},
            )
            self.assertEqual(status, 405)
            self.assertEqual(headers.get_content_type(), 'application/json')
            self.assertEqual(headers.get_content_charset(), 'utf-8')
            self.assertEqual(
                json.loads(body), {'ok': False, 'error': '僅接受 POST 請求。'}
            )

        with self.subTest(case='P4 empty text'):
            status, _, body = self.post_json('', csrf=self.fixture.csrf)
            self.assertEqual(status, 400)
            self.assertEqual(
                json.loads(body), {'ok': False, 'error': '請輸入要記帳的內容。'}
            )

        with self.subTest(case='P5 501 Unicode characters'):
            status, _, body = self.post_json('帳' * 501, csrf=self.fixture.csrf)
            self.assertEqual(status, 400)
            self.assertEqual(
                json.loads(body),
                {'ok': False, 'error': '內容過長，請縮短至 500 字以內。'},
            )

        with self.subTest(case='P6 valid text with empty API key'):
            status, headers, body = self.post_json(valid_text, csrf=self.fixture.csrf)
            self.assertEqual(status, 500)
            self.assertEqual(headers.get_content_type(), 'application/json')
            self.assertEqual(headers.get_content_charset(), 'utf-8')
            self.assertEqual(
                json.loads(body),
                {'ok': False, 'error': '系統尚未設定 Gemini API 金鑰，請洽管理員。'},
            )

        with self.subTest(case='P7 no entries were created by P1-P6'):
            with self.fixture.connect() as db:
                entries_after = db.execute('SELECT COUNT(*) FROM entries').fetchone()[0]
            self.assertEqual(entries_after, entries_before)

    @unittest.skip(P8_SKIP_REASON)
    def test_p8_twenty_first_call_rate_limit(self):
        pass


if __name__ == '__main__':
    unittest.main(verbosity=2)
