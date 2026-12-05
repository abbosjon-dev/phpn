package phpn.push;

import java.math.BigInteger;
import java.security.KeyFactory;
import java.security.KeyPair;
import java.security.KeyPairGenerator;
import java.security.PrivateKey;
import java.security.PublicKey;
import java.security.interfaces.ECPublicKey;
import java.security.spec.ECGenParameterSpec;
import java.security.spec.ECParameterSpec;
import java.security.spec.ECPoint;
import java.security.spec.ECPublicKeySpec;
import java.security.spec.PKCS8EncodedKeySpec;
import java.util.Arrays;
import javax.crypto.Cipher;
import javax.crypto.KeyAgreement;
import javax.crypto.Mac;
import javax.crypto.spec.GCMParameterSpec;
import javax.crypto.spec.SecretKeySpec;

/**
 * phpn: Web Push decryption (RFC 8291, Content-Encoding aes128gcm — RFC 8188) for the UnifiedPush receiver.
 * Plain Java (javax.crypto): the same code runs on Android and on a desktop JVM (where it is tested against phpn's
 * Phpn\Push::encrypt()). The user agent key pair is P-256; its public key travels as the 65-byte uncompressed point.
 */
public final class WebPush {
    private WebPush() {}

    /** a new P-256 key pair */
    public static KeyPair newKeyPair() throws Exception {
        KeyPairGenerator g = KeyPairGenerator.getInstance("EC");
        g.initialize(new ECGenParameterSpec("secp256r1"));
        return g.generateKeyPair();
    }

    /** the 65-byte uncompressed point of a public key */
    public static byte[] rawPublic(PublicKey key) {
        ECPoint w = ((ECPublicKey) key).getW();
        byte[] out = new byte[65];
        out[0] = 4;
        copy32(w.getAffineX(), out, 1);
        copy32(w.getAffineY(), out, 33);
        return out;
    }

    private static void copy32(BigInteger v, byte[] out, int at) {
        byte[] b = v.toByteArray(); // big-endian, maybe with a leading 0 or shorter than 32 bytes
        int n = Math.min(b.length, 32);
        System.arraycopy(b, b.length - n, out, at + 32 - n, n);
    }

    /** a private key from its PKCS#8 encoding */
    public static PrivateKey privateKey(byte[] pkcs8) throws Exception {
        return KeyFactory.getInstance("EC").generatePrivate(new PKCS8EncodedKeySpec(pkcs8));
    }

    /** a public key from its 65-byte point, on the curve of `params` */
    static PublicKey publicKey(byte[] raw, ECParameterSpec params) throws Exception {
        if (raw.length != 65 || raw[0] != 4) throw new IllegalArgumentException("not an uncompressed P-256 point");
        ECPoint p = new ECPoint(new BigInteger(1, Arrays.copyOfRange(raw, 1, 33)), new BigInteger(1, Arrays.copyOfRange(raw, 33, 65)));
        return KeyFactory.getInstance("EC").generatePublic(new ECPublicKeySpec(p, params));
    }

    private static byte[] hmac(byte[] key, byte[]... parts) throws Exception {
        Mac m = Mac.getInstance("HmacSHA256");
        m.init(new SecretKeySpec(key, "HmacSHA256"));
        for (byte[] p : parts) m.update(p);
        return m.doFinal();
    }

    /** HKDF-SHA256 with one output block (length at most 32) */
    private static byte[] hkdf(byte[] salt, byte[] ikm, byte[] info, int length) throws Exception {
        byte[] prk = hmac(salt, ikm);
        return Arrays.copyOf(hmac(prk, info, new byte[] {1}), length);
    }

    private static byte[] concat(byte[]... parts) {
        int n = 0;
        for (byte[] p : parts) n += p.length;
        byte[] out = new byte[n];
        int at = 0;
        for (byte[] p : parts) {
            System.arraycopy(p, 0, out, at, p.length);
            at += p.length;
        }
        return out;
    }

    private static byte[] ascii(String s) {
        byte[] b = new byte[s.length() + 1]; // with the terminating 0 the RFCs ask for
        for (int i = 0; i < s.length(); i++) b[i] = (byte) s.charAt(i);
        return b;
    }

    /** does it look like an aes128gcm Web Push message (the key id is a 65-byte P-256 point)? */
    public static boolean looksEncrypted(byte[] body) {
        return body != null && body.length >= 21 + 65 + 17 && (body[20] & 0xff) == 65 && body[21] == 4;
    }

    /** decrypts an aes128gcm body for the user agent keys (private key, its 65-byte public point, the auth secret) */
    public static byte[] decrypt(byte[] body, PrivateKey uaPrivate, byte[] uaPublic, byte[] auth) throws Exception {
        if (!looksEncrypted(body)) throw new IllegalArgumentException("not an aes128gcm Web Push message");
        byte[] salt = Arrays.copyOfRange(body, 0, 16);
        int rs = ((body[16] & 0xff) << 24) | ((body[17] & 0xff) << 16) | ((body[18] & 0xff) << 8) | (body[19] & 0xff);
        byte[] asPublic = Arrays.copyOfRange(body, 21, 86);
        if (rs < 18) throw new IllegalArgumentException("bad record size");
        KeyAgreement ka = KeyAgreement.getInstance("ECDH");
        ka.init(uaPrivate);
        ka.doPhase(publicKey(asPublic, ecParams()), true);
        byte[] ecdh = ka.generateSecret();
        byte[] ikm = hkdf(auth, ecdh, concat(ascii("WebPush: info"), uaPublic, asPublic), 32);
        byte[] cek = hkdf(salt, ikm, ascii("Content-Encoding: aes128gcm"), 16);
        byte[] nonce = hkdf(salt, ikm, ascii("Content-Encoding: nonce"), 12);
        java.io.ByteArrayOutputStream out = new java.io.ByteArrayOutputStream();
        int at = 86;
        for (long seq = 0; at < body.length; seq++) {
            int end = (int) Math.min((long) at + rs, body.length);
            byte[] iv = nonce.clone();
            for (int b = 11; b >= 4; b--) iv[b] ^= (byte) (seq >>> (8 * (11 - b)));
            Cipher c = Cipher.getInstance("AES/GCM/NoPadding");
            c.init(Cipher.DECRYPT_MODE, new SecretKeySpec(cek, "AES"), new GCMParameterSpec(128, iv));
            byte[] plain = c.doFinal(body, at, end - at);
            int n = plain.length;
            while (n > 0 && plain[n - 1] == 0) n--; // padding
            boolean last = end == body.length;
            if (n == 0 || plain[n - 1] != (last ? 2 : 1)) throw new IllegalArgumentException("bad padding");
            out.write(plain, 0, n - 1);
            at = end;
        }
        return out.toByteArray();
    }

    private static ECParameterSpec params;

    /** the P-256 curve parameters (from a generated key: no curve constants to get wrong) */
    static synchronized ECParameterSpec ecParams() throws Exception {
        if (params == null) params = ((ECPublicKey) newKeyPair().getPublic()).getParams();
        return params;
    }
}
