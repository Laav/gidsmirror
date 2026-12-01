import hashlib
import json
import pathlib
import shutil
import subprocess
import sys
import time

NAMES = {'eu':'eu-8k-epg.xml.gz', 'eu-light':'eu-8k-epg-light.xml.gz', 'world':'world-epg.xml.gz'}

def git(*args):
    return subprocess.check_output(['git', *args], text=True, timeout=180).strip()

def digest(path):
    with open(path,'rb') as f:
        return hashlib.file_digest(f,'sha256').hexdigest()

def publish(region, output):
    name = NAMES[region]
    meta = f'epg-stats-{region}.json'
    candidate = output / name
    data = json.loads((output / meta).read_text())
    if digest(candidate) != data['sha256'] or candidate.stat().st_size != data['bytes'] or not data['complete']:
        raise RuntimeError('Invalid generated candidate')
    git('config','user.name','github-actions[bot]')
    git('config','user.email','41898282+github-actions[bot]@users.noreply.github.com')
    for attempt in range(1,6):
        try:
            # Never force-push. Reapply only this region onto latest remote HEAD.
            git('fetch','--depth=1','origin','main')
            git('reset','--hard','FETCH_HEAD')
            old = pathlib.Path(meta)
            if old.exists():
                previous = json.loads(old.read_text())
                if previous.get('source_at',0) > data['source_at']:
                    print('A newer source is already published; refusing stale overwrite.')
                    return
            if pathlib.Path(name).is_file() and digest(name)==data['sha256'] and old.exists():
                previous = json.loads(old.read_text())
                if previous.get('sha256') == data['sha256'] and previous.get('source_at',0) >= data['source_at']:
                    print('Identical publication already present and verified.')
                    return
            shutil.copyfile(candidate,name)
            data['published_at'] = int(time.time())
            pathlib.Path(meta).write_text(json.dumps(data,indent=2)+'\n')
            git('add','--',name,meta)
            if git('status','--porcelain','--',name,meta):
                git('commit','-m',f'EPG update ({region})')
            expected = git('rev-parse',f'HEAD:{name}')
            expected_meta = git('rev-parse',f'HEAD:{meta}')
            git('push','origin','HEAD:refs/heads/main')
            git('fetch','--depth=1','origin','main')
            if git('rev-parse',f'FETCH_HEAD:{name}') != expected or git('rev-parse',f'FETCH_HEAD:{meta}') != expected_meta:
                raise RuntimeError('Remote verification failed')
            print(f'Publication verified: {name} ({data["sha256"]})')
            return
        except (subprocess.CalledProcessError, subprocess.TimeoutExpired, RuntimeError) as exc:
            print(f'Publication attempt {attempt}/5 failed: {type(exc).__name__}',flush=True)
            if attempt == 5:
                raise
            time.sleep(5*attempt)

if __name__ == '__main__':
    publish(sys.argv[1],pathlib.Path(sys.argv[2]))
