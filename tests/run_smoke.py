from pathlib import Path
import os, subprocess, time, socket, secrets, sys, shutil, tempfile
p=Path(__file__).resolve().parents[1]
name='where-me-review-'+secrets.token_hex(4)
password=secrets.token_hex(16)
docker=['docker','--context','desktop-linux']
php_exe=shutil.which('php')
if not php_exe:
    raise SystemExit('PHP CLI is required')
php=[php_exe]
if os.name == 'nt':
    extension_dir=Path(php_exe).parent/'ext'
    modules=subprocess.check_output([php_exe,'-m'],text=True).splitlines()
    php+=['-d',f'extension_dir="{extension_dir}"']
    for extension in ['pdo_pgsql','openssl']:
        if extension not in modules:
            php+=['-d','extension='+extension]
def call(args, **kw):
    return subprocess.run(args,cwd=p,check=True,**kw)
created=False
server=None
try:
    call(docker+['run','--rm','-d','--pull','never','--name',name,'-p','127.0.0.1::5432','-e','POSTGRES_USER=review','-e','POSTGRES_DB=review','-e','POSTGRES_PASSWORD='+password,'postgres:16-alpine'],stdout=subprocess.DEVNULL)
    created=True
    port=subprocess.check_output(docker+['port',name,'5432/tcp'],text=True).strip().rsplit(':',1)[1]
    for _ in range(60):
        if subprocess.run(docker+['exec',name,'pg_isready','-h','127.0.0.1','-U','review','-d','review'],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL).returncode==0:break
        time.sleep(1)
    else: raise RuntimeError('Test postgres not ready')
    time.sleep(2)
    env=os.environ.copy()
    env.update(DATABASE_DSN=f'pgsql:host=127.0.0.1;port={port};dbname=review',DATABASE_USER='review',DATABASE_PASSWORD=password,APP_KEY=secrets.token_hex(32),INITIAL_ADMIN_USERNAME='review_admin',INITIAL_ADMIN_PASSWORD='ReviewAdmin123!')
    call(php+['bin/migrate.php'],env=env)
    call(php+['bin/ensure-admin.php'],env=env)
    # Seed only the temporary database; the directory test must not call a geocoder.
    seed = """
        UPDATE profiles SET first_name = 'Test', last_name = 'Point',
            country = 'Russia', city = 'Kazan', street = 'Private Street',
            latitude = 55.78432, longitude = 49.12876
        WHERE user_id = (SELECT id FROM users WHERE username = 'review_admin')
    """
    call(docker + ['exec', name, 'psql', '-U', 'review', '-d', 'review', '-c', seed])
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0))
        http_port=sock.getsockname()[1]
    with tempfile.TemporaryFile() as f:
        server=subprocess.Popen(php+['-S',f'127.0.0.1:{http_port}','-t','public','public/router.php'],cwd=p,env=env,stdout=f,stderr=f,creationflags=subprocess.CREATE_NO_WINDOW if os.name == 'nt' else 0)
        for _ in range(30):
            try:
                with socket.create_connection(('127.0.0.1',http_port),timeout=1):break
            except OSError: time.sleep(1)
        else: raise RuntimeError('PHP server not ready')
        try: call([sys.executable,'tests/smoke.py',f'http://127.0.0.1:{http_port}', '--map-fixture'])
        except subprocess.CalledProcessError:
            f.flush()
            f.seek(0)
            print(f.read().decode('utf-8',errors='replace')[-2500:])
            raise
finally:
    if server is not None:
        server.terminate()
        server.wait(timeout=10)
    if created: subprocess.run(docker+['stop',name],stdout=subprocess.DEVNULL,check=True)
