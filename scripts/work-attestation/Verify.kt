// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

package app.secpal.workattestation

import com.android.keyattestation.verifier.*
import com.android.keyattestation.verifier.challengecheckers.ChallengeMatcher
import com.google.gson.Gson
import com.google.gson.JsonObject
import com.google.protobuf.ByteString
import java.io.ByteArrayInputStream
import java.math.BigInteger
import java.security.cert.CertificateFactory
import java.security.cert.X509Certificate
import java.security.interfaces.ECPublicKey
import java.time.Instant
import java.util.Base64
import java.util.HexFormat
import kotlin.system.exitProcess

private const val MAX_INPUT = 1_200_000
private val base64 = Base64.getUrlDecoder()
private val gson = Gson()

private fun canonicalBytes(input: String, min: Int, max: Int): ByteArray {
    val decoded = base64.decode(input)
    require(decoded.size in min..max)
    require(Base64.getUrlEncoder().withoutPadding().encodeToString(decoded) == input)
    return decoded
}

private fun verify(request: JsonObject): Map<String, Any> {
    val nonce = canonicalBytes(request["nonce"].asString, 32, 32)
    val signer = HexFormat.of().parseHex(request["signer"].asString)
    val version = request["version"].asLong
    val model = request["model"].asString
    require(signer.size == 32 && version > 0 && model.length in 1..128)
    val presented = request.getAsJsonArray("chain")
    require(presented.size() in 3..8)
    val factory = CertificateFactory.getInstance("X.509")
    val chain = presented.map { item ->
        val der = canonicalBytes(item.asString, 1, 8192)
        ByteArrayInputStream(der).use { stream ->
            val certificate = factory.generateCertificate(stream) as X509Certificate
            require(stream.available() == 0 && certificate.encoded.contentEquals(der))
            certificate
        }
    }

    val denied = request.getAsJsonArray("denied").map { it.asString }.toSet()
    val serials = chain.map { it.serialNumber.toString(16) }
    require(serials.none(denied::contains))
    val anchors = GoogleTrustAnchors().filterNot {
        it.trustedCert.serialNumber.toString(16) in denied
    }.toSet()
    require(anchors.any { it.trustedCert == chain.last() })
    val application = AttestationApplicationId(
        setOf(AttestationPackageInfo("io.secpal", BigInteger.valueOf(version))),
        setOf(ByteString.copyFrom(signer)),
    )
    var description: KeyDescription? = null
    val verifier = Verifier(
        { anchors }, { denied }, { Instant.now() }, application,
        constraintConfig {
            attestationApplicationId { AttestationApplicationIdConstraint.STRICT }
            additionalConstraint { SecurityLevelConstraint.MATCHES_CERTIFICATE }
        },
    )
    val result = verifier.verify(
        chain,
        ChallengeMatcher(ByteString.copyFrom(nonce)),
        log = object : LogHook {
            override fun createRequestLog() = object : VerifyRequestLog {
                override fun logKeyDescription(keyDescription: KeyDescription) {
                    description = keyDescription
                }
            }
        },
    )
    require(result is VerificationResult.Success)
    require(result.deviceLocked && result.verifiedBootState == VerifiedBootState.VERIFIED)
    require(result.securityLevel in setOf(SecurityLevel.TRUSTED_ENVIRONMENT, SecurityLevel.STRONG_BOX))
    val attested = requireNotNull(description)
    val hardware = attested.hardwareEnforced
    require(attested.uniqueId.isEmpty && hardware.attestationIdSerial == null &&
        hardware.attestationIdImei == null && hardware.attestationIdSecondImei == null &&
        hardware.attestationIdMeid == null)
    require(attested.softwareEnforced.attestationApplicationId == application)
    require(hardware.origin == Origin.GENERATED && hardware.algorithms == BigInteger.valueOf(3) &&
        hardware.keySize == BigInteger.valueOf(256) && hardware.ecCurve == BigInteger.ONE &&
        hardware.purposes == setOf(BigInteger.TWO) && hardware.digests == setOf(BigInteger.valueOf(4)))
    val key = result.publicKey as ECPublicKey
    require(key.params.curve.field.fieldSize == 256)
    require(hardware.attestationIdModel == model && hardware.osVersion != null)
    return mapOf(
        "public_key_der" to Base64.getUrlEncoder().withoutPadding().encodeToString(key.encoded),
        "certificate_serials" to serials,
        "valid_until" to chain.minOf { it.notAfter.toInstant().epochSecond },
    )
}

fun main() {
    try {
        val input = System.`in`.readNBytes(MAX_INPUT + 1)
        require(input.size in 1..MAX_INPUT)
        val request = gson.fromJson(input.toString(Charsets.UTF_8), JsonObject::class.java)
        println(gson.toJson(verify(request)))
    } catch (_: Exception) {
        System.err.println("Work attestation denied")
        exitProcess(1)
    }
}
