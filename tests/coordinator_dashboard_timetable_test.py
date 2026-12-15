"""Linux integration check. Use python3 with requests, bs4 and XAMPP_ROOT set to the XAMPP directory.

Only a new temporary server is used. No application DB config or credentials are read.
"""
import os
import secrets
import shutil
import socket
import subprocess
import tempfile
import time
from contextlib import contextmanager
from pathlib import Path

import requests
from bs4 import BeautifulSoup

ROOT = Path(__file__).resolve().parents[1]
X = Path(os.environ['XAMPP_ROOT'])
PHP = X / 'bin/php'
PAGE = 'coordinator/timetable_requirements.php'
YEARS = ['Overall', '1st Year', '2nd Year', '3rd Year', '4th Year']


@contextmanager
def running(args, env, directory):
    with subprocess.Popen(args, cwd=directory, env=env, stdout=subprocess.DEVNULL,
                          stderr=subprocess.DEVNULL) as process:
        try:
            yield process
        finally:
            process.terminate()
            process.wait(timeout=15)


def check_app(url, token, password, sql):
    def login(user):
        session = requests.Session()
        session.trust_env = False
        session.headers['X-Test'] = token
        response = session.post(url + 'auth/login.php', timeout=5, data={
            'email': f'u{user}@example.invalid', 'password': password})
        assert response.status_code == 200 and response.url.endswith('dashboard.php'), user
        assert 'logout.php' in response.text and 'Warning:' not in response.text
        return session, BeautifulSoup(response.content, 'html.parser')

    for role in (1, 2, 4, 5, 6, 7):
        other, dashboard = login(role)
        assert not dashboard.select_one('.coordinator-kpi-grid') and 'Fixture booking' not in dashboard.text
        assert other.get(url + PAGE, allow_redirects=False).status_code == 302

    session, dashboard = login(3)
    cards = dashboard.select('.coordinator-kpi-grid .kpi-card')
    assert [(c.select_one('.kpi-label').text, c.select_one('.kpi-number').text)
            for c in cards] == [('Available Today', '5'), ('Pending Task Requests', '1'),
                                ('Pending Replacements', '1')]
    assert dashboard.select_one('.donut-center strong').text == '6'
    assert 'EMP4' not in dashboard.text and 'EMP6' not in dashboard.text
    assert '83%' in dashboard.text and 'Upcoming Schedule' not in dashboard.text
    assert 'Fixture booking' in dashboard.text and 'Expired booking' not in dashboard.text
    assert 'u2' in dashboard.select_one('.leave-list').text
    assert 'u2' in dashboard.select_one('.alert-list').text
    assert 'academic_mapping.php' in str(dashboard)
    assert 'No recent task allocations.' in dashboard.text
    assert 'EMP4' not in session.get(url + 'coordinator/availability.php').text
    assert 'Warning:' not in session.get(url + 'coordinator/additional_tasks.php').text

    def page(year):
        r = session.get(url + PAGE, params={'year': year}, timeout=5)
        assert r.status_code == 200 and 'Warning:' not in r.text
        b = BeautifulSoup(r.content, 'html.parser')
        assert [x['value'] for x in b.select('#yearFilter button')] == YEARS
        assert b.select_one('#yearFilter .active')['value'] == (year if year in YEARS else 'Overall')
        return b

    for index, year in enumerate(YEARS):
        subjects = [el.text for el in page(year).select('.slot-meta strong')]
        assert sorted(subjects) == ([f'Year{i}' for i in range(5)] if not index else [f'Year{index}'])
    assert len(page('invalid').select('.timetable-slot-card')) == 5
    chosen = YEARS[2]
    form = page(chosen)
    options = form.select('.instructor-select option[value]:not([value=""])')
    assert [o['value'] for o in options] == ['1', '2', '3']
    assert all('EMP' in o.text for o in options) and form.select_one('.add-instructor-btn')
    csrf = form.select_one('[name=csrf_token]')['value']
    path = url + PAGE + '?year=2nd+Year'
    assert session.post(path, data={'action': 'autofill', 'requirement_id': 2}).status_code == 403

    def act(action, **fields):
        data = dict(action=action, csrf_token=csrf, requirement_id=2, **fields)
        r = session.post(path, data=data, allow_redirects=False, timeout=6)
        assert r.status_code == 303 and r.headers['Location'] == PAGE.split('/')[-1] + '?year=2nd+Year'
        return page(chosen)

    def assign(*ids):
        return act('assign_instructors', **{'instructor_ids[]': ids})

    def slots():
        return sql('SELECT instructor_id, auto_assigned FROM timetable_slots WHERE requirement_id=2 ORDER BY instructor_id')

    for bad in [1, 4, 5, 6, 7, 8, 9, 99, '2junk']:
        assign(1, bad)
        assert not slots()
    # An error writing the academic audit must also undo slot and status changes.
    sql("CREATE TRIGGER reject_event BEFORE INSERT ON ucsc_workload_events FOR EACH ROW SIGNAL SQLSTATE '45000'")
    assert 'could not be saved' in assign(1).text
    assert not slots() and sql('SELECT status FROM timetable_requirements WHERE id=2') == 'Open'
    sql('DROP TRIGGER reject_event')
    manual = assign(1, 3)
    assert 'Manual' in manual.text and slots() == '1\t0\n3\t0'
    assert len(manual.select('.instructor-select option')) == 2
    assign(1)
    assert slots() == '1\t0\n3\t0'
    slot = sql('SELECT id FROM timetable_slots WHERE requirement_id=2 AND instructor_id=3')
    act('remove_slot', slot_id=slot)
    assert slots() == '1\t0'
    auto = act('autofill')
    assert 'Auto-assigned' in auto.text and slots() == '1\t0\n2\t1'
    completed = act('complete_requirement')
    assert completed.select_one('[value=reopen_requirement]') and not completed.select_one('.assign-instructors-form')
    assert '2nd Year' in completed.select_one('.slot-meta').text
    slot = sql('SELECT id FROM timetable_slots WHERE requirement_id=2 AND instructor_id=1')
    act('remove_slot', slot_id=slot)
    assign(3)
    assert slots() == '1\t0\n2\t1'
    assert act('reopen_requirement').select_one('.assign-instructors-form')
    assert sql('SELECT reason FROM ucsc_workload_events ORDER BY id').splitlines() == [
        'instructor_assigned', 'instructor_removed', 'autofill', 'requirement_finalized', 'requirement_reopened']
    assert sql('SELECT COUNT(*) FROM ucsc_activity_allocations') == '0'
    assert sql('SELECT COUNT(*) FROM ucsc_timetable_links') == '1'
    assert sql('SELECT status FROM ucsc_workload_terms') == 'published'
    assert 'Auto-assigned' in page('Overall').text
    assert len(page('2nd Year').select('.timetable-slot-card')) == 1
    # Additional assignments and urgent replacement also enforce the account filters.
    next_monday = sql("SELECT CURDATE() + INTERVAL (7-WEEKDAY(CURDATE())) DAY")
    params = dict(search_submitted=1, date=next_monday, start_time='10:00', end_time='12:00', task_type_id=1)
    suggestions = session.get(url + 'coordinator/smart_suggestions.php', params=params).text
    assert [i for i in range(1,10) if f'EMP{i}' in suggestions] == [3, 7, 9]
    task = dict(csrf_token=csrf, title='Workshop', description='Fixture', task_type_id=1, stream_id=1,
                preferred_date=next_monday, start_time='14:00', end_time='15:00', duration_hours=1,
                urgency='Medium', location='Lab A')
    for iid in (4, 5, 6, 7, 1):
        r = session.post(url + 'coordinator/additional_tasks.php', data=dict(task, assign_instructor_id=iid))
        assert r.status_code == 200 and 'Warning:' not in r.text
        assert sql('SELECT COUNT(*) FROM task_assignments') == ('1' if iid == 1 else '0')
    assert sql('SELECT academic_stream_id FROM additional_task_requests WHERE title="Workshop"') == '1'
    for iid in (1, 4, 5, 6, 7, 2):
        data = dict(csrf_token=csrf, assign_replacement=1, task_assignment_id=1, new_instructor_id=iid)
        r = session.post(url + 'coordinator/urgency_replacements.php', data=data)
        assert r.status_code == 200 and 'Warning:' not in r.text
        assert sql('SELECT instructor_id FROM task_assignments') == ('2' if iid == 2 else '1')
    print('PASS: seven dashboards, KPIs, five years, eligibility, CSRF, assignment lifecycle, audit rollback and publication isolation')


def fixtures(sql, password):
    hashed = subprocess.check_output([PHP, '-r', 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT);'],
                                     input=password, text=True)
    for user in range(1, 16):
        role = user if user <= 7 else (5 if user == 12 else 2)
        status = 'inactive' if user == 10 else 'active'
        sql(f"INSERT INTO users(id,username,email,password,full_name,role_id,status) "
            f"VALUES ({user},'u{user}','u{user}@example.invalid','{hashed}','u{user}',{role},'{status}')")
    for i, user in enumerate([2,8,9,10,11,12,13,14,15], 1):
        status = 'inactive' if i == 5 else 'active'
        sql(f"INSERT INTO instructors(id,user_id,employee_id,first_name,last_name,department_id,"
            f"academic_stream_id,max_weekly_hours,status) VALUES({i},{user},'EMP{i}','Test','User',1,"
            f"{2 if i == 7 else 1},{3 if i == 3 else 2},'{status}')")
    for i in range(1, 6):
        sql(f"INSERT INTO timetable_requirements(id,day_of_week,start_time,end_time,subject,academic_stream_id,"
            f"required_instructors,student_year) VALUES({i},'Monday','10:00','12:00','Year{i%5}',1,2,"
            f"{i if i < 5 else 'NULL'})")
    sql("""
        INSERT INTO timetable_slots(instructor_id,day_of_week,start_time,end_time,subject) VALUES
          (3,'Monday','09:00','10:00','Adjacent'),(8,'Monday','11:00','12:00','Clash'),(9,'Friday','09:00','10:00','Capacity');
        INSERT INTO leave_records(instructor_id,start_date,end_date,status) VALUES
          (1,CURDATE(),CURDATE(),'Approved'),(1,CURDATE(),CURDATE(),'Approved'),(2,CURDATE(),CURDATE(),'Pending');
        INSERT INTO additional_task_requests(title,task_type_id,requested_by,urgency) VALUES ('Task',1,3,'Urgent');
        INSERT INTO replacement_requests(requested_by_instructor_id,reason) VALUES (1,'Test');
        INSERT INTO lecture_hall_bookings(room_id,booked_by_user_id,booking_date,start_time,end_time,purpose) VALUES
          (1,3,CURDATE()+INTERVAL 1 DAY,'10:00','11:00','Fixture booking'),
          (1,3,CURDATE()-INTERVAL 1 DAY,'10:00','11:00','Expired booking');
        INSERT INTO ucsc_workload_terms(academic_year,semester,revision,status,formula_version,source_policy,created_at,published_at)
          VALUES ('2025/2026',1,1,'published','ucsc-v1','synthetic-test',NOW(),NOW());
        INSERT INTO ucsc_course_offerings(term_id,offering_key,title) VALUES (1,'test','Test');
        INSERT INTO ucsc_timetable_links(requirement_id,offering_id,category,occurrence_key,linked_at)
          VALUES (2,1,'lecture','one',NOW());
    """)


def main(tmp):
    web = tmp / 'web'
    for name in ['auth','admin','coordinator','chief_coordinator','director','non_academic',
                 'project_coordinator','includes','instructor','assets']:
        shutil.copytree(ROOT / name, web / name)
    (web / 'config').mkdir()
    for name in ['config.php', 'db.example.php']:
        shutil.copy(ROOT / 'config' / name, web / 'config' / name.replace('.example', ''))
    data = tmp / 'data'
    sock = tmp / 'test.sock'
    token = secrets.token_hex(24)
    env = dict(os.environ, HOME=str(tmp), DB_SOCKET=str(sock), DB_NAME='coordtest',
               DB_USER=subprocess.check_output(['id','-un'], text=True).strip(), DB_PASS='', DB_HOST='localhost')
    args = ['--no-defaults', f'--basedir={X}', f'--datadir={data}']
    subprocess.run([X/'bin/mysql_install_db', *args, '--auth-root-authentication-method=socket',
                    '--skip-test-db'], env=env, cwd=tmp, stdout=subprocess.DEVNULL, check=True)
    with running([X/'sbin/mysqld', *args, '--skip-networking', '--skip-slave-start', '--event-scheduler=OFF',
                  f'--socket={sock}', f'--pid-file={tmp}/db.pid', f'--tmpdir={tmp}',
                  f'--innodb-data-home-dir={data}/', f'--innodb-log-group-home-dir={data}/',
                  f'--aria-log-dir-path={data}/'], env, tmp) as server:
        for _ in range(100):
            if sock.is_socket():
                break
            time.sleep(.1)
        assert sock.is_socket() and server.poll() is None
        client = [X/'bin/mysql','--no-defaults','--protocol=SOCKET',f'--socket={sock}','-NB']
        subprocess.run(client, input='CREATE DATABASE coordtest CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;',
                       env=env, check=True, text=True)

        def sql(query):
            return subprocess.check_output([*client, 'coordtest'], input=query, text=True, env=env).strip()

        sql((ROOT / 'database/smart_instructor_system_full.sql').read_text())
        password = secrets.token_urlsafe(24)
        fixtures(sql, password)
        router = tmp / 'router.php'
        router.write_text("<?php if (($_SERVER['HTTP_X_TEST']??'')!=='"+token+"') {http_response_code(403);exit;} return false;")
        with socket.socket() as s:
            s.bind(('127.0.0.1', 0))
            host = '127.0.0.1:' + str(s.getsockname()[1])
        with running([PHP,'-d',f'session.save_path={tmp}','-S',host,'-t',web,router], env, tmp) as http:
            time.sleep(.3)
            assert http.poll() is None
            check_app('http://' + host + '/', token, password, sql)


if __name__ == '__main__':
    with tempfile.TemporaryDirectory(prefix='sic-coord-') as directory:
        main(Path(directory))
