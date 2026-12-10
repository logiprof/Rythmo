// Vérifie une signature JWT ES256 (VAPID) avec la clé publique brute en base64url.
const crypto = require('crypto');
const [jwt, pubB64] = process.argv.slice(2);
const [h, c, s] = jwt.split('.');
const raw = Buffer.from(pubB64, 'base64url');
const key = crypto.createPublicKey({ key: Buffer.concat([Buffer.from('3059301306072a8648ce3d020106082a8648ce3d030107034200', 'hex'), raw]), format: 'der', type: 'spki' });
const ok = crypto.verify('sha256', Buffer.from(h + '.' + c), { key, dsaEncoding: 'ieee-p1363' }, Buffer.from(s, 'base64url'));
const claims = JSON.parse(Buffer.from(c, 'base64url').toString());
console.log(ok && claims.aud && claims.exp > Date.now() / 1000 && claims.sub.startsWith('mailto:') ? 'valid' : 'invalid');
