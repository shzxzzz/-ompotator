<?php
declare(strict_types=1);
// Isolated design probe, not application migrations or acceptance of production business logic.
$root=dirname(__DIR__,2);
$dir=$root.'/.cache/e00-probe-'.bin2hex(random_bytes(6));
mkdir($dir,0777,true);
$db=new PDO('sqlite:'.$dir.'/probe.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys=ON; PRAGMA journal_mode=WAL; PRAGMA busy_timeout=100; PRAGMA synchronous=FULL;');
$checks=[];
function verify(bool $condition,string $name):void{global $checks;if(!$condition)throw new RuntimeException($name);$checks[]=$name;}
function rejects(callable $action,string $name):void{try{$action();}catch(PDOException $e){verify(true,$name);return;}throw new RuntimeException('Expected constraint failure: '.$name);}
$db->exec("CREATE TABLE rooms(id INTEGER PRIMARY KEY);INSERT INTO rooms VALUES(1),(2);
CREATE TABLE participants(id INTEGER PRIMARY KEY, room_id INTEGER NOT NULL REFERENCES rooms(id), name TEXT NOT NULL);
INSERT INTO participants VALUES(1,1,'Тёзка'),(2,1,'Тёзка'),(3,2,'Другой');
CREATE TABLE queue_entries(id INTEGER PRIMARY KEY,room_id INTEGER NOT NULL REFERENCES rooms(id),participant_id INTEGER NOT NULL REFERENCES participants(id),state TEXT NOT NULL CHECK(state IN ('waiting','called')),UNIQUE(room_id,participant_id));
CREATE UNIQUE INDEX one_called ON queue_entries(room_id) WHERE state='called';
INSERT INTO queue_entries VALUES(1,1,1,'called'),(2,1,2,'waiting');
CREATE TABLE runs(id INTEGER PRIMARY KEY,room_id INTEGER NOT NULL REFERENCES rooms(id),state TEXT NOT NULL);
CREATE UNIQUE INDEX one_open ON runs(room_id) WHERE state='open';
INSERT INTO runs VALUES(1,1,'open');
CREATE TABLE attempts(id INTEGER PRIMARY KEY,run_id INTEGER NOT NULL REFERENCES runs(id),participant_id INTEGER NOT NULL REFERENCES participants(id),UNIQUE(run_id,participant_id));
INSERT INTO attempts VALUES(1,1,1);
CREATE TABLE marks(id INTEGER PRIMARY KEY,room_id INTEGER NOT NULL REFERENCES rooms(id),roster_id INTEGER,participant_id INTEGER REFERENCES participants(id));
CREATE UNIQUE INDEX one_roster_mark ON marks(room_id,roster_id) WHERE roster_id IS NOT NULL;
CREATE UNIQUE INDEX one_participant_mark ON marks(room_id,participant_id) WHERE participant_id IS NOT NULL;
INSERT INTO marks VALUES(1,1,10,NULL);UPDATE marks SET participant_id=1 WHERE id=1;");
verify((int)$db->query("SELECT count(*) FROM participants WHERE name='Тёзка'")->fetchColumn()===2,'Same names remain distinct records');
rejects(fn()=>$db->exec("UPDATE queue_entries SET state='called' WHERE id=2"),'Only one called participant per room');
rejects(fn()=>$db->exec("INSERT INTO queue_entries VALUES(3,1,1,'waiting')"),'No duplicate active queue entry');
rejects(fn()=>$db->exec("INSERT INTO runs VALUES(2,1,'open')"),'Only one accepting test run per room');
$db->exec("INSERT INTO runs VALUES(2,2,'open'),(3,1,'closed')");verify(true,'Other rooms and closed runs do not block opening');
rejects(fn()=>$db->exec('INSERT INTO attempts VALUES(2,1,1)'),'One attempt per participant and run');
rejects(fn()=>$db->exec('INSERT INTO marks VALUES(2,1,10,NULL)'),'Roster mark cannot duplicate before or after linking participant');
rejects(fn()=>$db->exec('INSERT INTO marks VALUES(3,1,NULL,1)'),'Participant mark cannot duplicate linked roster mark');
rejects(fn()=>$db->exec("INSERT INTO participants VALUES(99,99,'Чужой')"),'Foreign keys enabled');
$other=new PDO('sqlite:'.$dir.'/probe.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$other->exec('PRAGMA busy_timeout=100');
$db->exec('BEGIN IMMEDIATE');rejects(fn()=>$other->exec('BEGIN IMMEDIATE'),'Concurrent writer cannot enter active immediate transaction');$db->exec('ROLLBACK');
verify($db->query('PRAGMA journal_mode')->fetchColumn()==='wal','WAL enabled');
verify((int)$db->query('PRAGMA synchronous')->fetchColumn()===2,'Synchronous FULL enabled');
$backup=$dir.'/backup.sqlite';$db->exec('VACUUM INTO '.$db->quote($backup));$copy=new PDO('sqlite:'.$backup);verify($copy->query('PRAGMA integrity_check')->fetchColumn()==='ok','Consistent backup passes integrity_check');verify($copy->query('PRAGMA foreign_key_check')->fetchAll()===[],'Backup passes foreign_key_check');verify((int)$copy->query('SELECT count(*) FROM participants')->fetchColumn()===3,'Backup preserves records');
$db->beginTransaction();$db->exec('DELETE FROM queue_entries WHERE room_id=1');$db->commit();verify((int)$db->query('SELECT count(*) FROM queue_entries WHERE room_id=1')->fetchColumn()===0,'Active queue can be deleted at room close');
$result=['date'=>'2026-12-15','php'=>PHP_VERSION,'sqlite'=>$db->query('SELECT sqlite_version()')->fetchColumn(),'passed'=>count($checks),'checks'=>$checks,'scope'=>'Isolated schema and backup feasibility; not application acceptance'];
if(!is_dir($root.'/docs/checks'))mkdir($root.'/docs/checks',0777,true);
file_put_contents($root.'/docs/checks/e00-sqlite.json',json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL);
echo json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
