
const { Client } = require('ssh2');
const fs = require('fs');
const HOST = process.env.DEPLOY_HOST || 'YOUR_SERVER_IP';
const KEY = process.env.USERPROFILE + '/.ssh/claude.pem';
const REMOTE_ROOT = process.env.DEPLOY_ROOT || `/www/wwwroot/${HOST}_7070/doo`;
const conn = new Client();
conn.on('ready', () => {
  conn.exec('sed -n "60,95p" ' + REMOTE_ROOT + '/server/api/recommend_images.php', (err, s) => {
    let o = '';
    s.on('data', d => o += d);
    s.stderr.on('data', d => o += d);
    s.on('close', () => { console.log('OUT>>>' + o.trim() + '<<<'); conn.end(); });
  });
});
conn.on('error', e => { console.log('SSH err:', e.message); process.exit(1); });
conn.connect({ host: HOST, port: 22, username: 'root', privateKey: fs.readFileSync(KEY) });

