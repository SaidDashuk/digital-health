"""Проверка веб-маршрутов Digital Health через HTTP."""
import argparse
import http.cookiejar
import json
import os
import re
import urllib.error
import urllib.parse
import urllib.request

parser = argparse.ArgumentParser()
parser.add_argument("base")
parser.add_argument("--authenticated", action="store_true")
parser.add_argument("--exercise", action="store_true")
args = parser.parse_args()
base = args.base.rstrip("/") + "/"
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))


def request(path="", data=None, headers=None):
    url = urllib.parse.urljoin(base, path)
    req = urllib.request.Request(url, data, headers or {})
    try:
        response = opener.open(req, timeout=15)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        return response.code, response.headers, response.read().decode("utf-8")


status, headers, body = request()
assert status == 200 and "Digital Health" in body and "Демонстрация" in body, (status, body[:120])
assert "X-Content-Type-Options" in headers
assert request("assets/app.css")[0] == 200
assert request("manifest.json")[0] == 200
assert request("index.php?api=overview")[0] == 401
status, _, body = request("index.php?page=login")
assert status == 200 and re.search(r'name="csrf" value="([^"]+)"', body)
print("Публичная страница, статические файлы и закрытый API проверены.")

if args.authenticated:
    csrf = re.search(r'name="csrf" value="([^"]+)"', body).group(1)
    login = urllib.parse.urlencode({"action": "login", "csrf": csrf, "password": os.environ["DH_TEST_PASSWORD"]}).encode()
    assert request("index.php", login)[0] == 200
    status, _, overview = request("index.php?api=overview")
    assert status == 200 and json.loads(overview)["success"]
    assert request("index.php?api=recheck", b'{"id":1}', {"Content-Type": "application/json"})[0] == 403
    print("Вход, сессия владельца и CSRF проверены.")

    if args.exercise:
        assert json.loads(overview)["data"]["worker_ok"], "No fresh worker tick"
        status, _, devices = request("index.php?page=devices")
        assert status == 200
        csrf = re.search(r'name="csrf" value="([^"]+)"', devices).group(1)
        payload = urllib.parse.urlencode({"action": "pair", "csrf": csrf, "back": "devices"}).encode()
        status, _, new_code = request("index.php", payload)
        assert status == 200 and 'alt="QR для подключения"' in new_code
        pin = re.search(r'class="pair-code">(\d{10})</p>', new_code).group(1)
        data = json.dumps({"code": pin, "label": "Smoke-test", "platform": "windows"}).encode()
        headers = {"Content-Type": "application/json"}
        status, _, paired = request("index.php?api=v1/pair", data, headers)
        assert status == 200
        token = json.loads(paired)["data"]["token"]
        expected = {"Authorization": "Bearer " + token, **headers}
        try:
            assert request("index.php?api=v1/pair", data, headers)[0] == 409
            assert request("index.php?api=v1/overview", headers=expected)[0] == 200
        finally:
            assert request("index.php?api=v1/disconnect", b"{}", expected)[0] == 200
        assert request("index.php?api=v1/overview", headers=expected)[0] == 401
        print("Планировщик, QR-код, одноразовое подключение и отзыв устройства проверены.")
