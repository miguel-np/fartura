const { Buffer } = require('node:buffer');
const crypto = require('node:crypto');

function totpCode(secret, timestamp = Math.floor(Date.now() / 1000)) {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  let buffer = 0;
  let bits = 0;
  const bytes = [];

  for (const character of secret) {
    const value = alphabet.indexOf(character.toUpperCase());
    if (value < 0) {
      throw new Error('Invalid TOTP secret.');
    }
    buffer = (buffer << 5) | value;
    bits += 5;
    if (bits >= 8) {
      bits -= 8;
      bytes.push((buffer >> bits) & 0xff);
    }
  }

  const counter = Math.floor(timestamp / 30);
  const counterBuffer = Buffer.alloc(8);
  counterBuffer.writeUInt32BE(Math.floor(counter / 0x100000000), 0);
  counterBuffer.writeUInt32BE(counter >>> 0, 4);
  const digest = crypto.createHmac('sha1', Buffer.from(bytes)).update(counterBuffer).digest();
  const offset = digest[19] & 0x0f;
  const value = ((digest[offset] & 0x7f) << 24)
    | ((digest[offset + 1] & 0xff) << 16)
    | ((digest[offset + 2] & 0xff) << 8)
    | (digest[offset + 3] & 0xff);

  return String(value % 1_000_000).padStart(6, '0');
}

module.exports = { totpCode };
