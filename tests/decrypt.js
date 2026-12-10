// Déchiffre un message Web Push aes128gcm comme le ferait un navigateur (RFC 8291).
const crypto = require('crypto');
const fs = require('fs');
const d = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const body = Buffer.from(d.body, 'base64');
const auth = Buffer.from(d.auth, 'base64');
const uaPub = Buffer.from(d.pub, 'base64');
const salt = body.subarray(0, 16);
const idlen = body[20];
const asPub = body.subarray(21, 21 + idlen);
const cipher = body.subarray(21 + idlen);
const priv = crypto.createPrivateKey(d.pem);
const pubKey = crypto.createPublicKey({ key: Buffer.concat([Buffer.from('3059301306072a8648ce3d020106082a8648ce3d030107034200', 'hex'), asPub]), format: 'der', type: 'spki' });
const secret = crypto.diffieHellman({ privateKey: priv, publicKey: pubKey });
const hmac = (k, m) => crypto.createHmac('sha256', k).update(m).digest();
const prkKey = hmac(auth, secret);
const ikm = hmac(prkKey, Buffer.concat([Buffer.from('WebPush: info\0'), uaPub, asPub, Buffer.from([1])]));
const prk = hmac(salt, ikm);
const cek = hmac(prk, Buffer.from('Content-Encoding: aes128gcm\0\x01')).subarray(0, 16);
const nonce = hmac(prk, Buffer.from('Content-Encoding: nonce\0\x01')).subarray(0, 12);
const dec = crypto.createDecipheriv('aes-128-gcm', cek, nonce);
dec.setAuthTag(cipher.subarray(cipher.length - 16));
const plain = Buffer.concat([dec.update(cipher.subarray(0, cipher.length - 16)), dec.final()]);
let end = plain.length - 1;
while (end >= 0 && plain[end] === 0) end--;
if (plain[end] !== 2) { console.log('délimiteur manquant'); process.exit(1); }
console.log(plain.subarray(0, end).toString());
