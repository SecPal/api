<!--
SPDX-FileCopyrightText: 2026 SecPal Contributors
SPDX-License-Identifier: CC0-1.0
-->

# Personnel evidence policy sources

The German initial product scope was delegated and approved under
[SecPal/api#3113](https://github.com/SecPal/api/issues/3113). The following
technical source review is dated **2026-11-29**. The rules use the official
consolidated statutory text and the EU judgments linked below. Review the
applicability for the employer, the record and the particular processing
purpose. Record the applicable source, its effective version, the review
date and the applicability decision with each rule. `de-2026-11-29.v1`
identifies the application rule implementation reviewed on that date.

## Processing and access

The GDPR requires purpose limitation, minimization, lawful processing,
storage limitation and protection by design. Articles 9 and 10 require
separate conditions for special categories and criminal data. Article 17
provides grounds for erasure and exceptions. Article 18 regulates
restriction and subsequent processing. Each evidence purpose needs a
reviewed basis. This includes any reliance on BDSG § 26 or a collective
agreement. The Court of Justice requires employment rules under GDPR
Article 88 to respect its limits and the underlying necessity requirements.
Customer-specific legal applicability and production privacy acceptance
remain with their respective authorities.

- [GDPR Articles 5, 6, 9, 10, 17, 18, 25 and 88](https://eur-lex.europa.eu/eli/reg/2016/679/oj/eng)
- [BDSG § 26](https://www.gesetze-im-internet.de/bdsg_2018/__26.html)
- [CJEU C-34/21, ECLI:EU:C:2023:270](https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX:62021CJ0034)
- [CJEU C-65/23, ECLI:EU:C:2024:1051](https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX:62023CJ0065)

## Retention and purpose boundaries

| Rule                    | Reviewed applicability and event                                                                                                                                                                                        | Source                                                                                                                                                                                        |
| ----------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Guard employment end    | Records under § 21(2) sentence 2 no. 1 and evidence under § 21(3) nos. 2–5. Preserve through the end of the third German calendar year after the relevant employment ends.                                              | [BewachV § 21(4) no. 2](https://www.gesetze-im-internet.de/bewachv_2019/__21.html)                                                                                                            |
| Guard contract end      | § 21(2) sentence 1, § 21(3) no. 1 and related documents. The relevant contract end supplies the event.                                                                                                                  | [BewachV § 21(4) no. 1](https://www.gesetze-im-internet.de/bewachv_2019/__21.html)                                                                                                            |
| Guard record creation   | Other applicable records and evidence covered by § 21 use creation of that record.                                                                                                                                      | [BewachV § 21(4) sentence 1](https://www.gesetze-im-internet.de/bewachv_2019/__21.html)                                                                                                       |
| BWR upload copy         | The employer-held copy made for registering a person under § 11b(5). Destroy immediately after successful upload is confirmed. Authority approval and the register's own deletion are separate events.                  | [GewO § 11b(5)](https://www.gesetze-im-internet.de/gewo/__11b.html)                                                                                                                           |
| Work authorization copy | The enumerated copy required from an employer under § 4a(5). Preserve during the relevant employment. Review separately evidenced continuing purposes afterward.                                                        | [AufenthG § 4a(5) sentence 3 no. 2](https://www.gesetze-im-internet.de/aufenthg_2004/__4a.html)                                                                                               |
| Claim-defense review    | The three-calendar-year post-employment target is a product review recommendation. Establish the actual continuing claim-defense purpose and distinguish accrual, knowledge and applicable suspension or special rules. | [Product decision](https://github.com/SecPal/api/issues/3113), [BGB § 195](https://www.gesetze-im-internet.de/bgb/__195.html), [BGB § 199](https://www.gesetze-im-internet.de/bgb/__199.html) |
| Redundant material      | Evaluate after verified fulfillment or cancellation of the specific purpose. Check every remaining lawful purpose and restriction.                                                                                      | [GDPR Articles 5, 17 and 18](https://eur-lex.europa.eu/eli/reg/2016/679/oj/eng)                                                                                                               |

Guard registration, service instructions, acknowledgments and ID-related
obligations have distinct records within
[§ 16 BewachV](https://www.gesetze-im-internet.de/bewachv_2019/__16.html),
[§ 17 BewachV](https://www.gesetze-im-internet.de/bewachv_2019/__17.html) and
[§ 18 BewachV](https://www.gesetze-im-internet.de/bewachv_2019/__18.html).
Resolve the exact record within § 21 before choosing a retention rule.
Separate BWR upload copies from independently required work-authorization
evidence, even if the same original document supports both purposes.

The manual BWR workflow accepts a purpose-bound authorized observation of
external upload completion and a separate declaration of employer-copy
destruction. The declaration records what the operator reported. Record
the subsequent register status and applicable identifier independently.
The API accepts no upload-copy bytes, derivative or screenshot for this
purpose. At the coordinated activation, retire the legacy document-copy
inputs, generic onboarding attachments and approval-triggered file
deletion. Separately justified residence/work authorization copies use
their own reviewed evidence category.

## Application recovery boundary

The application owns decisions that change the applicable purpose event,
close or reopen a purpose, restrict processing, place or release a hold,
minimize metadata or erase business access. A verified employment end and
its handoff events for every applicable retained purpose commit together.
Each employment-based purpose identifies its exact employment period.
A closure records the event on which it was based. A corrected end
supersedes that event even when the purpose is already closed. Application
erasure checks both references before unlinking the content. A new
authorized review may reopen the purpose and keeps the earlier closure
decision in the ordered history. The same comparison applies after replay
against a snapshot that still contains the older employment decision.
The application decision and its durable handoff record commit in the
same PostgreSQL transaction. A pending decision suppresses disclosure
until acknowledgement. A decision identifier or pending result never
constitutes successful acknowledgement.

Composition binds `PersonnelPrivacyJournal` to the existing RecoverySet
evidence transport. Set `PERSONNEL_PRIVACY_STREAM_ID` to its deployment
stream UUID and `PERSONNEL_PRIVACY_VERIFICATION_KEY` to the base64-encoded
Ed25519 public key. The recovery evidence owner holds the signing key.
Set `PERSONNEL_PRIVACY_RECOVERY_VERIFICATION_KEY` to the separate,
base64-encoded Ed25519 public key of the existing RecoverySet authority.
Both are personnel privacy trust inputs. The API neither generates their
signing material nor uses the Global Identity Root.

Call `PrivacyRecovery::acknowledge` after the deciding transaction
commits. `PrivacyRecovery::nextPending` returns the exact first pending
decision when an action produces several handoff records. The channel
accepts the exact next stream and sequence once and
binds its receipt to the canonical decision digest. A returned receipt
certifies retention outside the applicable failure domain. The same
bytes can be published again after a lost acknowledgement. Conflicting
bytes and gaps fail. A channel failure leaves the pending state and
suppression in place. The RecoverySet evidence owner must preserve the
required interval and high-water mark independently of the selected
older database and object snapshot.

The RecoverySet authority additionally signs the coverage statement. Its
evidence must account for decisions committed but not yet handed off at
the fenced source, for the selected failure class. The independent
publication receipt and journal high-water mark alone cannot establish
that coverage. If the failure class cannot establish completeness, keep
the restored personnel evidence quarantined.

The format is versioned in `PrivacyDecision::canonicalBytes`,
`PrivacyDecision::receipt` and `PrivacyInterval::checkpoint`. The decision
binds the sequence, Tenant, record, exact object version, action, purpose,
decision actor and opaque authority reference. The interval binds the
stream, RecoverySet identity, snapshot sequence, independent high-water
mark and the ordered decision digest. The coverage statement binds that
checkpoint, the opaque coverage evidence ID and the verified failure
class. The interval carries no deleted contents,
filenames, free-text reasons, personal identifier copies or keys.

For an isolated restore under the existing RecoverySet authority:

1. Before starting any HTTP, queued, scheduled, search or export consumer,
   run `php artisan personnel-evidence:recover --quarantine`.
2. Verify the selected RecoverySet and its snapshot sequence and obtain
   the independent current high-water mark from the recovery evidence
   authority. Verify the coverage evidence for the selected failure
   class. Use the authenticated interval and independent coverage
   statement produced for those exact boundaries. Supply the high-water
   mark and RecoverySet identity from the independently verified inputs.
3. Run `php artisan personnel-evidence:recover --recovery-set=ID
--snapshot-sequence=N --latest-sequence=M --failure-class=CLASS
--interval=PATH` with the
   verified boundary values and read-only interval artifact. A missing,
   untrusted, stale, conflicting or unidentifiable decision keeps the
   application quarantined. A failed application rolls back the replay.
4. Release application consumers only after the existing isolated
   operational recovery acceptance succeeds. Every personnel-data
   consumer at the functional cutover uses the same application
   authorization and quarantine boundary, including content revalidation.

The application unlinks business content and clears the affected encrypted
metadata when erasure is authorized. The authoritative Object Storage
owners retain physical deletion and supported recovery-set integrity.
Neither this action nor successful replay demonstrates irreversible
destruction of every historical copy.

The [RecoverySet verification owner](https://github.com/SecPal/deployment/issues/109#issuecomment-7256141378)
owns independent preservation of the signed evidence. The
[restore consumer](https://github.com/SecPal/deployment/issues/110#issuecomment-7256141612)
owns application in the isolated drill and release checks. The
[authoritative object delivery](https://github.com/SecPal/api/issues/1598)
retains object publication and its existing GC and recovery boundaries.

## Recording an employment end

Receipt, applicable notice and an authorized decision establishing the
effective end are distinct facts. German dismissal and mutual termination
require the form specified by BGB § 623, which excludes electronic form.
An application approval or signature observation cannot establish legal
validity. Review applicable notice rules and the procedural facts for the
particular case. Fixed-date or purpose-based expiry use their applicable
conditions. The scope also includes separately reviewed court or
settlement evidence.

- [BGB § 130](https://www.gesetze-im-internet.de/bgb/__130.html)
- [BGB § 622](https://www.gesetze-im-internet.de/bgb/__622.html)
- [BGB § 623](https://www.gesetze-im-internet.de/bgb/__623.html)
- [KSchG § 4](https://www.gesetze-im-internet.de/kschg/__4.html)
- [KSchG § 7](https://www.gesetze-im-internet.de/kschg/__7.html)
- [TzBfG § 15](https://www.gesetze-im-internet.de/tzbfg/__15.html)

The conditions for electronic transmission of employment terms under
NachwG § 2 are a separate question. The sector exception refers to the
sectors in SchwarzArbG § 2a(1), which include security services. Check
employment-specific and sector-specific written-form requirements before
accepting evidence for a particular workflow.

- [NachwG § 2](https://www.gesetze-im-internet.de/nachwg/__2.html)
- [SchwarzArbG § 2a](https://www.gesetze-im-internet.de/schwarzarbg_2004/__2a.html)
