import base64
import hashlib
import hmac
import http.cookiejar
import json
import re
import struct
import sys
import time
import urllib.error
import urllib.request
from urllib.parse import urlparse

BASE = sys.argv[1]
assert urlparse(BASE).hostname in {'127.0.0.1', 'localhost'}, 'Use a local isolated test server only'
checks = 0


class Client:
    def __init__(self):
        self.http = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar())
        )
        self.csrf = ""
        body = self.request("/", expected=200, raw=True).decode()
        self.csrf = re.search(r'name="csrf-token" content="([^"]+)"', body)[1]

    def request(self, path, method="GET", data=None, expected=200, csrf=True,
                raw=False, content_type="application/json"):
        global checks
        headers = {"Content-Type": content_type}
        if csrf:
            headers["X-CSRF-Token"] = self.csrf
        if data is not None and not isinstance(data, bytes):
            data = json.dumps(data).encode()
        request = urllib.request.Request(BASE + path, data=data, method=method, headers=headers)
        try:
            response = self.http.open(request, timeout=15)
        except urllib.error.HTTPError as error:
            response = error
        body = response.read()
        assert response.code == expected, (method, path, expected, response.code, body[:300])
        checks += 1
        if raw:
            return body
        result = json.loads(body)
        self.csrf = result.get("csrf_token", self.csrf)
        return result


def code_for(secret, timestamp):
    key = base64.b32decode(secret)
    digest = hmac.new(key, struct.pack(">Q", timestamp // 30), hashlib.sha1).digest()
    offset = digest[-1] & 15
    return f"{(struct.unpack('>I', digest[offset:offset+4])[0] & 0x7fffffff) % 1000000:06d}"


def login(client, username, password):
    return client.request("/api/auth/login", "POST", {"username": username, "password": password})


user = Client()
user.request("/api/me", expected=401)
user.request("/api/map/users", expected=401)
data = {"username": "review_user", "password": "ReviewUser123!", "password_confirmation": "ReviewUser123!"}
user.request("/api/auth/register", "POST", data, expected=419, csrf=False)
user.request("/api/auth/register", "POST", data, expected=201)
user.request("/api/auth/register", "POST", data, expected=409)
user.request("/api/auth/login", "POST", {"username": "review_user", "password": "wrong"}, expected=401)
assert login(user, "review_user", "ReviewUser123!")["user"]["role"] == "user"
me = user.request("/api/me")
user_id = me["user"]["id"]
user.request("/api/admin/users", expected=403)
user.request("/api/profile", "PUT", {"first_name": "", "last_name": "Test"}, expected=422)
profile = {"first_name": "Test", "last_name": "User", "country": None, "city": None, "street": None}
assert user.request("/api/profile", "PUT", profile)["user"]["first_name"] == "Test"
points = user.request("/api/map/users")["users"]
if "--map-fixture" in sys.argv:
    assert len(points) == 1
    point = points[0]
    assert point["id"] != user_id
    assert point == {
        "id": point["id"], "first_name": "Test", "last_name": "Point",
        "city": "Kazan", "country": "Russia", "photo_url": None,
        "latitude": 55.78, "longitude": 49.13,
    }, "Unexpected public map fields or coordinate precision"
else:
    assert points == []
png = base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRmgAAAAASUVORK5CYII=")
body = b"--reviewboundary\r\nContent-Disposition: form-data; name=\"photo\"; filename=\"test.png\"\r\nContent-Type: image/png\r\n\r\n" + png + b"\r\n--reviewboundary--\r\n"
photo = user.request("/api/profile/photo", "POST", body, content_type="multipart/form-data; boundary=reviewboundary")["user"]["photo_url"]
assert user.request(photo, raw=True) == png
user.request("/api/profile/password", "PUT", {"current_password": "wrong", "new_password": "NewReview123!"}, expected=422)
user.request("/api/profile/password", "PUT", {"current_password": "ReviewUser123!", "new_password": "NewReview123!"})
setup = user.request("/api/profile/2fa/setup", "POST", {"password": "NewReview123!"})
assert "otpauth://" in setup["otpauth_uri"]
user.request("/api/profile/2fa/cancel-setup", "POST", {})
setup = user.request("/api/profile/2fa/setup", "POST", {"password": "NewReview123!"})
code = code_for(setup["secret"], int(time.time()))
enabled = user.request("/api/profile/2fa/enable", "POST", {"password": "NewReview123!", "code": code})
assert enabled["enabled"] and len(enabled["recovery_codes"]) == 10
recovery = enabled["recovery_codes"]
user.request("/api/auth/logout", "POST", {})
assert login(user, "review_user", "NewReview123!")["two_factor_required"]
user.request("/api/auth/2fa/cancel", "POST", {})
assert login(user, "review_user", "NewReview123!")["two_factor_required"]
user.request("/api/auth/2fa/verify", "POST", {"code": recovery[0]})
user.request("/api/auth/logout", "POST", {})
assert login(user, "review_user", "NewReview123!")["two_factor_required"]
user.request("/api/auth/2fa/verify", "POST", {"code": recovery[0]}, expected=401)
user.request("/api/auth/2fa/verify", "POST", {"code": recovery[1]})
new_codes = user.request("/api/profile/2fa/recovery-codes", "POST", {"password": "NewReview123!", "code": recovery[2]})
assert len(new_codes["recovery_codes"]) == 10
user.request("/api/profile/2fa/disable", "POST", {"password": "NewReview123!"})
assert not user.request("/api/me")["two_factor_enabled"]
admin = Client()
assert login(admin, "review_admin", "ReviewAdmin123!")["user"]["role"] == "admin"
admin_id = admin.request("/api/me")["user"]["id"]
if "--map-fixture" in sys.argv:
    assert point["id"] == admin_id
    admin.request("/api/profile", "PUT", profile)
    assert user.request("/api/map/users")["users"] == []
admin_profile = admin.request('/api/me')['user']
blocked_edit = {**profile, 'username': 'blocked_admin_change', 'role': 'user'}
admin.request(f'/api/admin/users/{admin_id}', 'PATCH', blocked_edit, expected=409)
assert admin.request('/api/me')['user'] == admin_profile
admin.request(f'/api/admin/users/{admin_id}', 'PATCH', {**blocked_edit, 'role': 'invalid'}, expected=422)
admin.request(f"/api/admin/users/{admin_id}", "DELETE", expected=409)
created = admin.request("/api/admin/users", "POST", {"username": "review_extra", "password": "ReviewExtra123!", "first_name": "Another", "last_name": "User"}, expected=201)["user"]
assert created["first_name"] == "Another"
target = created["id"]
updated = admin.request(f'/api/admin/users/{target}', 'PATCH', {'username': 'review_extra', **profile, 'role': 'admin'})['user']
assert updated['first_name'] == profile['first_name'] and updated['role'] == 'admin'
updated = admin.request(f'/api/admin/users/{target}', 'PATCH', {'username': 'review_extra', **profile, 'role': 'user'})['user']
assert updated['role'] == 'user'
extra = Client()
assert login(extra, 'review_extra', 'ReviewExtra123!')['user']['role'] == 'user'
admin.request(f"/api/admin/users/{target}", "DELETE")
admin.request(f"/api/admin/users/{user_id}", "DELETE")
admin.request(f"/api/admin/users/{user_id}", "DELETE", expected=404)
admin.request("/api/not-real", expected=404)
print(f"OK: {checks} HTTP checks (auth, CSRF, profile, photo, 2FA, admin, map)")
