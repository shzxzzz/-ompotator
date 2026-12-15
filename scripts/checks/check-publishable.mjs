import {execFileSync} from 'node:child_process';
import path from 'node:path';
import {fileURLToPath} from 'node:url';

const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'../..');
const localDirectories=new Set(['.tools','.cache','.agents','.codex','.claude','.cursor','.windsurf','.continue','.skills','.hallmark']);
const rootDirectories=new Set(['docs','design','reports','artifacts','skills','vendor','node_modules','backups','exports','imports']);

export function isLocalOnly(file){
    const normalized=file.replaceAll('\\','/').replace(/^\.\//,'').toLowerCase();
    const parts=normalized.split('/');
    const name=parts.at(-1);
    const legalNotice=['license.txt','copying.txt','notice.txt'].includes(name);
    return parts.some(part=>localDirectories.has(part))
        || rootDirectories.has(parts[0])
        || /^\.github\/(?:agents|instructions|prompts)\//.test(normalized)
        || /\.(?:md|mdx)$/.test(name)
        || (name.endsWith('.txt')&&!legalNotice)
        || name==='.mcp.json'
        || (name==='.env'||(name.startsWith('.env.')&&name!=='.env.example'))
        || name==='auth.json'
        || /\.(?:pem|key|p12|pfx|sqlite|sqlite3|db)(?:-(?:wal|shm|journal))?$/.test(name)
        || normalized.startsWith('public/build/')
        || normalized==='public/hot'
        || normalized.startsWith('public/storage/')
        || (normalized.startsWith('bootstrap/cache/')&&name!=='.gitignore')
        || (normalized.startsWith('storage/')&&name!=='.gitignore');
}

if(process.argv.includes('--self-test')){
    const forbidden=['AGENTS.md','agents.MD','TZ_Student_Classroom.md','ROADMAP.md','TECH_STACK.md','README.md','docs/checks/result.json','design/classroom-demo.html','.hallmark/log.json','.agents/task.yaml','.codex/settings.json','.github/instructions/check.txt','notes.txt','.env','database/database.sqlite-wal','.tools/php/php.exe','storage/framework/sessions/example','bootstrap/cache/config.php','public/hot','public/storage/photo.png'];
    const allowed=['app/Models/User.php','resources/js/Pages/Classroom.vue','resources/css/app.css','database/migrations/create_rooms.php','tests/Feature/AccessTest.php','scripts/checks/check-publishable.mjs','composer.json','composer.lock','package.json','package-lock.json','vite.config.ts','.github/workflows/checks.yml','.gitignore','.gitattributes','.env.example','resources/fonts/LICENSE.txt','storage/framework/sessions/.gitignore','bootstrap/cache/.gitignore'];
    for(const file of forbidden)if(!isLocalOnly(file))throw Error('Local-only file accepted: '+file);
    for(const file of allowed)if(isLocalOnly(file))throw Error('Required source rejected: '+file);
    console.log(`Publication rules: ${forbidden.length+allowed.length} cases passed.`);
}else{
    const files=execFileSync('git',['ls-files','--cached','-z'],{cwd:root,encoding:'utf8'}).split('\0').filter(Boolean);
    const forbidden=files.filter(isLocalOnly);
    if(forbidden.length){console.error('Remove local-only files from the Git index before publishing:\n'+forbidden.join('\n'));process.exitCode=1;}
    else console.log(`Publication rules: ${files.length} indexed files checked; no local-only files found.`);
}
