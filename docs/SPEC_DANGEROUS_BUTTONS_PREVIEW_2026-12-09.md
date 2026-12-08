# مواصفة: معاينة وتأكيد قبل أي زرار بيغيّر المقايسة (2026-12-09)
> مواصفة تنفيذ بس، من غير كود. اتكتبت من قراءة الكود على فرع `wip-phase1-010-olap-headers` (`44546df` + شجرة العمل)، ومن `docs/RECON_172_2026-12-08.md` وهيدرز migrations 030 و031 و033. ما اتعدلش أي ملف تاني، وما اتكتبش في أي قاعدة.
> الاختصارات: `TCE` = `src/TrenchCalcEngine.php`، و`BR` = `src/BoqRepository.php`، و`BPS` = `src/BoqPreparationService.php`، و`SSE` = `src/SmartSuggestionEngine.php`، و`SQS` = `src/SiteQuestionService.php`، و`EPS` = `src/ExcelParserService.php`. والسطور من غير اسم ملف هي سطور `public/index.php`.

## 0) الملخص
| البند | القرار |
|---|---|
| الفكرة | أي route بيغيّر `wo_boq_items` أو إجماليات الأمر ما يتنفذش من أول ضغطة. أول POST بيرجّع **معاينة**، والتنفيذ بيحصل بس بـ POST تاني معاه **توكن تأكيد**. |
| طريقة المعاينة | **تشغيل ظِل:** نفس كود التنفيذ بالظبط بيشتغل جوه transaction، وبعدين لقطة قبل وبعد، وبعدين ROLLBACK. ده نفس نمط `--dry-run` في migrations 030-033 («applies, measures and rolls back»)، ونفس الـSAVEPOINT اللي في `BR::replaceRows` (BR:923). يعني مفيش dry-run منفصل لكل محرك، والمعاينة = التنفيذ بالحرف. |
| التوكن | مربوط بالمستخدم والأمر والإجراء والمدخلات، وبـ**hash الحالة قبل** وبـ**hash الفرق**. وقت التأكيد بيتعاد التشغيل جوه transaction حقيقية: لو الحالة اتغيرت أو الفرق طلع مختلف عن المعاينة، يحصل ROLLBACK ورفض. |
| النطاق | 26 route (17 محرك/جماعي، و9 سطر واحد)، و5 ثغرات اتلقت أثناء الحصر (§2-ج). |
| الجديد | كلاس واحد `src/BoqChangeGuard.php`، وclosure واحدة في `index.php`، وقالب معاينة واحد، وSuite BB. |

## 1) الحوادث، والمعاينة كانت هتعرض إيه
| الحادثة | الزرار | اللي حصل | اللي المعاينة كانت هتعرضه قبل التنفيذ |
|---|---|---|---|
| 19:22 → 19:25 و20:01، أمر 172 | «نقل أطوال الكروكي» (`ocr-to-trench`) وبعده «احسب المقايسة» | صفوف 649/650/651 (7,971 + 4 + 9 م) اتضافت فوق 198 مقطع. `301010201` من 2,604 لـ10,588 | المقاول 1,150,702.74 ← 1,678,529.80 (**+527,827.06، يعني +45.9%**)، والاستشاري 78,135.56 ← 111,792.62. وبانر أحمر «تغيير كبير» (§3-5) |
| 19:07، أمر #74 | «تطبيق» مقترح واحد بكود `307020002` | سطر اتشال مرتين (021 و028) رجع تاني | «يتضاف `307020002`»، والمقاول 2,576,651.26 ← 2,576,703.26 (+52.00) |
| 22:04، أمر 172 | «حفظ أعداد الكروكي» وكل الأعداد أصفار (audit 1763) | السطر 1157 `305020102`×19 (`user_reviewed`، قرار مالك) اتأرشف | «يتأرشف `305020102`×19 **متراجع من إنسان**»، والمقاول 1,157,761.74 ← 1,136,044.74 (−21,717.00) |

## 2) حصر الـroutes
### 2-أ) بيغيّر المقايسة بمحرك أو بشكل جماعي (فئة A، معاينة كاملة إلزامية)
| # | Route (POST) | السطر | الدالة/المحرك | dry-run أو معاينة موجودة؟ | فحص «معتمد» حالياً |
|---|---|---|---|---|---|
| A1 | `/orders/{id}/trench/calculate` | 1974 | `TCE::calculateAndSyncBoq` (TCE:865) | ✅ `TCE::boqSyncPlan` (TCE:1069)، قراءة بس، ومستخدم في `scripts/recalc_all.php:215` | `findById` برا الـtransaction |
| A2 | `/orders/{id}/trench/save` | 1900 | `TCE::editTrenchRows` (TCE:448)، وبعدها `calculateAndSyncBoq` لو فيه بنود حفر متولدة | ❌ (boqSyncPlan ما ينفعش قبل التعديل) | ✅ جوه tx (`FOR UPDATE`) |
| A3 | `/orders/{id}/trench/{rowId}/include` | 1843 | `TCE::setCalcExcluded` (TCE:518)، وبعدها `calculateAndSyncBoq` | ❌ | برا الـtx |
| A4 | `/orders/{id}/drawing-counts/save` | 2136 | `TCE::saveAndApplyDrawingCounts` (TCE:2032)، وجواها `BR::replaceRows` | جزئي: رفض الحفظ بأصفار من غير `confirm_zero_counts` (TCE:1992، من batch 9)، و`replaceRows` بيرجّع لو المجموعة هي هي. **مفيش معاينة** | برا الـtx |
| A5 | `/orders/{id}/auto-prepare` | 1278 | `BPS::autoPrepare` (BPS:142): قراءة المستندات المعلقة، و`addExtractedRows`، و`calculateAndSyncBoq`، و`syncQtyCalcToBoq`، و`saveAndApplyDrawingCounts`، و`applySuggestions(auto_extracted)`، و`autoFillOrderMetadata` | ❌، **ومش transaction واحدة** | برا الـtx |
| A6 | `/orders/{id}/documents/upload-batch` | 1504 | `IntakeService::ingestFile`، وبعدها `autoPrepare` (1543) | ❌ | برا الـtx (1542) |
| A7 | `/orders/intake` | 563 | `resolveByNumber`/`create`، و`ingestFile`، و`autoPrepare` (670) | ❌ | **مفيش خالص** (§2-ج G1) |
| A8 | `/orders/{id}/suggestions/apply` | 1324 | `SSE::buildSuggestions` (SSE:630، قراءة)، وبعدها `SSE::applySuggestions` (SSE:1125) | جزئي: `buildSuggestions` بيرجّع البند والكمية والقيمة، و`BR::rejectedSuggestionCodes` (BR:792) | برا الـtx |
| A9 | `/orders/{id}/scenario/apply` | 2878 | `SSE::applyScenarioPreset` (SSE:1215): `addTrenchRow`، و`calculateAndSyncBoq`، و`addItem` | ❌ | برا الـtx |
| A10 | `/orders/{id}/quantities/sync-boq` | 2827 | `EPS::syncQtyCalcToBoq` (EPS:779)، وجواها `replaceRows` | جزئي (`unchanged`) | برا الـtx |
| A11 | `/orders/{id}/boq/reprice` | 2112 | `BR::repriceForOrderContract` (BR:428) | ❌ | برا الـtx |
| A12 | `/orders/{id}/meta/update` | 2069 | `updateMetadata`، وبعدها `repriceForOrderContract` (2102) لو العقد أو السنة اتغيروا | ❌ | برا الـtx |
| A13 | `/orders/{id}/site-questions/accept-suggested` | 2025 | `SQS::acceptAllSuggested` (SQS:544)، وجواها `saveAnswer`، وجواها `TCE::saveSiteAnswer` (TCE:1645) | جزئي: `SQS::listForOrderId` بيعرض المقترح | برا (والمحرك بيقفل جوه) |
| A14 | `/orders/{id}/site-questions/bulk-no` | 2046 | `SQS::bulkAnswerNo` (SQS:591)، وجواها `saveSiteAnswer` (ممكن تأرشف سطور) | ❌ | برا (والمحرك بيقفل جوه) |
| A15 | `/orders/{id}/documents/{docId}/ocr-to-trench` | 2666 | `TCE::addExtractedRows` (TCE:716): صفوف حفر بس، والمقايسة بتتغير في أول A1/A5 | جزئي: idempotent، ورفض لو فيه مقاطع تفصيلية (قاعدة 031) | برا الـtx |
| A16 | `/catalog/save` | 891 | `upsertTracked`، و`$autoRepriceForCatalog` (176)، وجواها `BR::repriceOrderForCatalogChanges` (BR:561) **على كل الأوامر المفتوحة** | جزئي: `BR::findOpenOrdersForCatalogChanges` (BR:519) بيحدد الأوامر | ✅ المعتمد متساب (BR:536 و587) |
| A17 | `/catalog/import` | 934 | `importRows`، وبعدها نفس A16 | زي A16 | ✅ |

### 2-ب) بيغيّر سطر واحد صريح (فئة B: نفس الآلية، بس بمعاينة مختصرة)
| # | Route (POST) | السطر | الدالة | ملاحظة |
|---|---|---|---|---|
| B1 | `/orders/{id}/boq/add` | 2372 | `BR::addItem` (BR:57) | **مفيش `requirePermission`** (G2) |
| B2 | `/orders/{id}/boq/{itemId}/update` | 2464 | `BR::updateItem` (BR:182) | **مفيش `requirePermission`** (G2) |
| B3 | `/orders/{id}/boq/{itemId}/delete` | 2496 | `$archiveRowFromUi` (1774)، وجواها `BR::archiveItem` (BR:832) | فحص المعتمد جوه الـtx ✅ |
| B4 | `/orders/{id}/boq/{itemId}/quick-review` (AJAX) | 1433 | `updateItem` (1471) لو فيه كمية، و`verifyItem` | التأكيد مطلوب **بس لو الكمية اتغيرت** |
| B5 | `/orders/{id}/discrepancies/apply-calc` | 1560 | `BPS::applyCalcQtyToBoq` (BPS:399) | جزئي: `BPS::detectDiscrepancies` (BPS:346) |
| B6 | `/orders/{id}/drawing/propose` | 1671 | `BR::addItem` | |
| B7 | `/orders/{id}/extras/save` | 2174 | `TCE::addQuickSecExtras` (TCE:2250) | |
| B8 | `/orders/{id}/lab-tests/save` | 2195 | `TCE::addLabTestItems` (TCE:2309) | |
| B9 | `/orders/{id}/site-questions/answer` | 1996 | `SQS::saveAnswer`، وجواها `saveSiteAnswer` (بيضيف سطر أو يأرشفه) | |

**برا النطاق (ما بيغيّروش كمية أو سعر أو سطر في المقايسة):**
- `trench/add` (1741)، و`trench/{id}/delete` (1814): بيغيّروا صفوف الحفر بس، والمقايسة بتتغير عند A1.
- `boq/{id}/verify` (1717)، و`verify-all` (1729): بيغيّروا حالة المراجعة بس.
- `status` (1206): الاعتماد بيقفل السطور. و`new-version` (2350): بيفك القفل.
- `suggestions/reject`، و`meta/autofill` (1409)، و`proposals/decide` (2245، بيغيّر `rules_version` بس)، و`decisions/add`، و`frame-decisions`.
- المستندات: `documents/upload`، و`parse`، و`ocr-manual`، و`delete`.
- `materials/*`، و`quantities/add`، و`quantities/{id}/delete`، و`lifecycle`، و`stage`، و`collections/import`، و`sap/import`.
- `admin/rules/update`: بيعمل اقتراحات بس. و`material-links/confirm`. و`orders/{id}/delete`: حذف ناعم للأمر كله، للأدمن بس، وعليه `confirm()`.
- `DashboardController` و`OrderExportController`: GET بس.

### 2-ج) ثغرات اتلقت أثناء الحصر (تتقفل في نفس الدفعة)
| # | الثغرة | الدليل | العلاج |
|---|---|---|---|
| G1 | `/orders/intake` بيشغّل `autoPrepare` على أي أمر لقاه برقمه، **حتى لو معتمد**، ومن غير `requirePermission`. و`calculateAndSyncBoq` بيأرشف بنود `rules` من غير ما يبص على `approved_locked` (TCE:899). الكلام ده من القراءة، ولسه ما اتجربش | 563-673 | الحارس (§4) يرفض. والرفع نفسه يفضل شغال، لكن التجهيز يتحول لمعاينة (§3-6) |
| G2 | `boq/add` و`boq/{id}/update` من غير `requirePermission('orders.edit')`، فدور `finance` و`rule_owner` يقدروا يعدّلوا | 2372 و2464 | يتضاف `orders.edit` |
| G3 | أغلب فحوص «معتمد» بتتعمل بـ`findById` **قبل** الـtransaction، وده فيه سباق مع الاعتماد | A1 وA3 وA4 وغيرهم | الحارس بيفحص جوه الـtx بـ`FOR UPDATE` (§4) |
| G4 | `autoPrepare` مش transaction واحدة، فلو حصل فشل في النص بيفضل جزء متنفذ | BPS:142-336 | الحارس بيلفّه في transaction واحدة |
| G5 | `documents/upload` و`parse` و`ocr-manual` و`materials/add` من غير `orders.edit` ومن غير فحص معتمد. دي مدخلات، مش المقايسة | 2522 و2605 و2651 و2721 | خارج النطاق. تتسجل ملاحظة في ROADMAP |

## 3) التصميم الموحّد
### 3-1) ليه «تشغيل ظِل» ومش dry-run لكل محرك
| البديل | المشكلة |
|---|---|
| dry-run داخل كل محرك (زي `boqSyncPlan`) | 17 محرك يعني 17 نسخة من المنطق، وكل نسخة ممكن تختلف عن التنفيذ. و`boqSyncPlan` بيغطي A1 بس |
| **تشغيل ظِل (المختار)** | نفس الكود، فالمعاينة = التنفيذ. المحركات أصلاً بتحترم الـtransaction بتاعة اللي بيناديها (`$ownTx = !inTransaction()` في TCE:539 و893 و1656 و1741 و2048، وفي BR وEPS:793 وRulesEngine:757)، والـaudit والأرشيف في نفس القاعدة فبيرجعوا مع الـROLLBACK. وكل الجداول InnoDB (21 جدول في `database/schema.sql`) |

**قيود تشغيل الظِل:**
| القيد | الحل |
|---|---|
| `EPS::parseSapFile`/`parseQtyCalcFile`/`parseSecOfficialQtyCalc`/`parseUdsFile` بيفتحوا transaction من غير شرط (EPS:259 و617 و730 و991)، فلو اتنادوا جوه الظِل هيرموا exception | `autoPrepare` يتقسم (§3-6): قراءة المستندات المعلقة تتنفذ برا الحارس، لأنها ما بتلمسش المقايسة |
| OCR وقراءة الملفات بطيئة وبتكتب على الديسك | برا الحارس، بنفس التقسيم |
| أرقام `AUTO_INCREMENT` بتتحرق مع الـROLLBACK | مش مشكلة. وفي الـhash ما بنستخدمش أرقام الصفوف الجديدة |
| الـDDL بيعمل commit ضمني | مفيش DDL في أي route محمي. `OlapReportImporter` برا النطاق |
| الوقت بيتضاعف (معاينة + تأكيد) | مقبول. يتقاس على 172 (198 مقطع) في BB-12 |

### 3-2) المكوّنات
| المكوّن | المكان | الوظيفة |
|---|---|---|
| `BoqChangeGuard::snapshot(woId)` | جديد: `src/BoqChangeGuard.php` | (1) رأس الأمر: `status`، و`deleted_at`، و`contract_no`، و`price_year`، و`wo_type`، و`contractor_total`، و`consultant_total`. (2) سطور `wo_boq_items`: `id`، و`item_code`، و`description`، و`unit`، و`quantity`، والسعرين، و`source`، و`source_ref`، و`verification_state`، و`notes`. (3) ملخص الجداول الجانبية: صفوف الحفر (العدد ومجموع الطول حسب الطبقة)، و`wo_drawing_counts`، و`wo_site_answers` |
| `stateHash(snap)` | نفس الكلاس | sha256 لـJSON مرتّب لرأس الأمر والسطور (من غير timestamps) |
| `diff(before, after)` | نفس الكلاس | لكل سطر: **يتضاف**، أو **يتأرشف**، أو **تتغير الكمية/السعر/المراجعة**. وبعدين تجميع حسب `item_code` (اللي اتأرشف + اللي اتضاف بنفس الكود = «تتغير الكمية»، زي 2,604 ← 10,588)، والإجمالي قبل وبعد. والأعلام: `big`، و`human`، و`locked` |
| `diffHash(diff)` | نفس الكلاس | sha256 للفرق القياسي: السطور المؤرشفة بالـid، والسطور الجديدة **من غير id** (كود، وكمية بـ3 خانات، وسعرين بخانتين، و`source`، و`source_ref`، و`verification_state`)، والإجمالي بعد، والملخص الجانبي. ومستبعد منه: `derived_from`، و`created_at`، و`verified_at` |
| `preview(scope, actionKey, params, run)` | نفس الكلاس | `BEGIN`، و`SELECT … FOR UPDATE` على الأمر، ورفض لو معتمد أو محذوف، ولقطة قبل، و`run(params)`، ولقطة بعد، و`ROLLBACK`، و`diff`، وتخزين التوكن. وبترجّع `{diff, token, noop}` |
| `confirm(token, scope, actionKey, run)` | نفس الكلاس | التحقق من التوكن، و`BEGIN`، و`FOR UPDATE`، والمعتمد، والحالة قبل = `before_hash`، و`run(params المخزّنة)`، و`diff`، والفرق = `diff_hash`، ومفيش سطر `approved_locked` اتلمس، وبعدها `COMMIT` وaudit. ولو أي شرط فشل: `ROLLBACK`، ورفض، وaudit |
| `$guardedBoqAction(actionKey, orderId, back, run)` | `public/index.php` جنب `$archiveRowFromUi` (1774) | الـclosure الوحيدة اللي الـroutes بتنادي عليها: من غير `_confirm_token` يرجّع المعاينة، ومعاه ينفّذ |
| قالب المعاينة | جديد: `templates/orders/change_preview.php` | جدول الفرق، والإجمالي قبل وبعد، وفورم تأكيد (`_csrf_token` و`_confirm_token`، ولو لزم `_ack_big` و`_ack_human`) وزرار «إلغاء» بيرجّع لـ`back` |

### 3-3) التدفّق (واحد لكل الـroutes)
| الخطوة | الطلب | السيرفر |
|---|---|---|
| 1 | الزرار الحالي (POST عادي، من غير ما الفورم يتغير) | الحارس يلاقي `_confirm_token` مش موجود، فيعمل تشغيل ظِل ويعرض صفحة المعاينة (HTTP 200). **مفيش أي كتابة.** |
| 2أ | «أكّد التنفيذ» (POST بـ`_confirm_token` + CSRF) | `confirm`: تشغيل حقيقي بالمدخلات **المخزّنة في التوكن**، والـPOST التاني ما بيتقريش. وبعدين flash بالأرقام الفعلية، وredirect لـ`back` |
| 2ب | «إلغاء» | redirect لـ`back`، ومفيش أي تغيير |
| noop | الفرق فاضي، ومفيش تغيير جانبي | الصفحة بتقول «مفيش أي بند هيتغير» وما فيهاش زرار تنفيذ. ولو فيه تغيير جانبي بس (زي حفظ أعداد من غير ما بند يتغير)، الزرار يبان من غير `_ack` |
| AJAX (B4) | نفس الـendpoint | JSON: `{ok:false, needs_confirm:true, preview:{…}, token}`. والـJS في `show.php:323` يعرض الفرق، ولو اتأكد يبعت تاني بالتوكن |

الفورمات القديمة والـbookmarks بتفضل شغالة، بس دايماً هتقف عند المعاينة، يعني الأمان من السيرفر مش من الواجهة.

### 3-4) التوكن
| الحقل | القيمة |
|---|---|
| المكان | `$_SESSION['boq_change_previews'][token]`. أقصى عدد 20 توكن في الجلسة، والأقدم بيتشال (مفيش جدول جديد) |
| `token` | `bin2hex(random_bytes(16))` |
| مربوط بـ | `user_id`، و`session_id`، و`action_key` (اسم الـroute)، و`scope` (رقم الأمر، أو مجموعة أوامر في A16/A17)، و`params` (الـPOST من غير `_csrf_token` و`_confirm_token`)، و`params_hash`، و`before_hash`، و`diff_hash`، و`diff_summary`، و`created_at` |
| العمر | 15 دقيقة (`BoqChangeGuard::TTL`)، **واستخدام واحد بس**: بيتشال أول ما محاولة التأكيد تبدأ، سواء نجحت أو لأ |

| سبب الرفض وقت التأكيد | الرسالة (عربي) | audit |
|---|---|---|
| التوكن مش موجود، أو منتهي، أو اتستخدم قبل كده | «المعاينة انتهت أو اتستخدمت. اعمل معاينة جديدة» | `boq.change_refused` |
| مستخدم تاني، أو أمر تاني، أو إجراء تاني | «التأكيد مش لنفس الأمر/الإجراء» | نفسه |
| الأمر اتعمد أو اتحذف | `TCE::APPROVED_LOCK_MESSAGE` | نفسه |
| `stateHash` ≠ `before_hash` | «المقايسة اتغيرت بعد المعاينة. ما اتنفذش حاجة» | نفسه |
| `diffHash` ≠ `diff_hash` | «نتيجة التنفيذ طلعت مختلفة عن المعاينة. ما اتنفذش حاجة» | نفسه |
| الفرق بيلمس `approved_locked` | «مرفوض: سطر مقفول بالاعتماد» | `boq.guard_violation` |
| `big` أو `human` من غير `_ack_*` | «علّم إنك راجعت الفرق» | من غير audit |
| **نجاح** | — | `boq.change_confirmed`: قبل = الإجمالي و`before_hash`، وبعد = الإجمالي وملخص الفرق حسب الكود و`action_key` ووقت المعاينة |

### 3-5) شاشة المعاينة
| الجزء | المحتوى |
|---|---|
| الرأس | رقم الأمر، واسم الإجراء، والإجمالي (مقاول واستشاري): قبل ← بعد، والفرق، والنسبة |
| جدول البنود (حسب الكود) | الحالة (يتضاف / يتأرشف / تتغير الكمية / يتغير السعر)، والكود، والوصف، والكمية قبل ← بعد، وسعر المقاول قبل ← بعد، وإجمالي السطر قبل ← بعد، والمصدر، وشارة «متراجع من إنسان» (`user_reviewed` أو `source_ref LIKE 'owner_decision%'`، نفس معيار `TCE::isHumanDecidedBoqRow`) |
| تغييرات تانية | صفوف حفر هتتضاف أو تتأرشف (العدد والطول حسب الطبقة)، وأعداد الكروكي قبل ← بعد، وإجابات أسئلة الموقع، وحقول رأس الأمر (عقد/سنة) |
| بانر أحمر `big` | لو \|Δ مقاول\| ≥ 10% من الإجمالي قبل، **أو** ≥ 50,000 ر.س (ثوابت في الكلاس). لازم checkbox «راجعت الفرق» (`_ack_big`). حادثة 19:22 (+45.9%) كانت هتطلّعه |
| بانر برتقالي `human` | لو سطر متراجع من إنسان هيتأرشف أو كميته/سعره هيتغير. لازم `_ack_human`. حادثة 22:04 كانت هتطلّعه |
| اختياري (المرحلة 2) | الموانع (`errors`) قبل وبعد، بتشغيل `RulesEngine::evaluate` جوه الظِل |

### 3-6) حالات خاصة
| الحالة | المعالجة |
|---|---|
| A5 `autoPrepare` | يتقسم في BPS لدالتين: `parsePendingDocuments()` (BPS:144-179، قراءة الملفات، برا الحارس) و`buildBoq()` (BPS:181-336، جوه الحارس). و`autoPrepare()` نفسها تفضل بتنادي الاتنين (للاختبارات والسكربتات، فمفيش ميزة بتتشال). والـroute ينفّذ القراءة الأول وبعدين يعرض معاينة `buildBoq` |
| A6 وA7 (رفع الملفات) | الرفع والقراءة يتنفذوا فوراً زي ما هم (ما بيلمسوش المقايسة). وبعدها redirect لمعاينة `auto-prepare` بدل ما المقايسة تتبني تلقائياً. **ده تغيير سلوك:** المقايسة ما بقتش بتتبني من غير تأكيد (قرار ق-1 في §7) |
| A15 `ocr-to-trench` | الفرق المنفَّذ = صفوف حفر بس، وده اللي بيدخل في `diff_hash`. وزيادة على كده، **إسقاط للعرض بس:** جوه نفس الظِل يتشغل `calculateAndSyncBoq` ويتعرض «لو اتحسبت المقايسة بعد النقل: Δ». الجزء ده ما بيدخلش في الـhash |
| A4 الحفظ بأصفار | قاعدة batch 9 (`CONFIRM_ZERO_FIELD`) تفضل زي ما هي. التشغيل من غيرها بيرمي exception، فالمعاينة تعرض الرسالة. والمستخدم يعلّم الخانة الموجودة ويعمل معاينة تاني، فتبان السطور اللي هتتأرشف بالظبط |
| A8 (مقترح واحد أو الكل) | `rejectedSuggestionCodes` يفضل زي ما هو. والمعاينة تعرض كل سطر هيتضاف وقيمته |
| A16 وA17 (الكتالوج، كذا أمر) | `scope` = الأوامر اللي بيرجّعها `findOpenOrdersForCatalogChanges` جوه الظِل. وفيه جدول لكل أمر (الإجمالي قبل وبعد، وعدد السطور)، و`before_hash` = hash الأوامر دي كلها مع سطر الكتالوج قبل التعديل. في A17 الملف المرفوع يتحفظ في `storage/tmp/previews/{token}.{ext}` لحد التأكيد، وبعدها يتشال. **المرحلة 3** |
| B (سطر واحد) | نفس الحارس ونفس القالب، بس الجدول سطر واحد ومن غير بانرات إلا لو اتحققت الشروط |

### 3-7) اللي بيتعاد استخدامه بدل البناء من الأول
| الموجود | استخدامه هنا |
|---|---|
| نمط `--dry-run` في migrations 030-033 | أساس تشغيل الظِل |
| `BR::replaceRows` (SAVEPOINT) و`BR::sameRowSet` | بيفضلوا شغالين جوه الظِل زي ما هم. وقاعدة التطبيع (3 خانات للكمية، وخانتين للسعر) هي نفسها في `diffHash` |
| `CalculationEngine::summarizeBoq` | حساب الإجمالي في اللقطة (زي migration 033) |
| `TCE::isHumanDecidedBoqRow` | علم `human` |
| `TCE::boqSyncPlan` | مرجع في الاختبارات: فرق الظِل لـA1 لازم يساوي plan مقابل current (BB-9) |
| `$archiveRowFromUi` (1774) | نفس أسلوب الفحص جوه الـtx بـ`FOR UPDATE`، واتعمم في الحارس |
| `AuditLogger::log` | أحداث `boq.change_confirmed` و`boq.change_refused` و`boq.guard_violation` |

## 4) الأوامر المعتمدة والمقفولة
| الطبقة | القاعدة |
|---|---|
| 1. الحارس (جديد، وهو المرجع) | في `preview` وفي `confirm`: `SELECT status, deleted_at FROM work_orders WHERE id = ? FOR UPDATE` **جوه** الـtransaction. لو `approved` أو محذوف: رفض بـ`APPROVED_LOCK_MESSAGE`، ومفيش معاينة ولا تنفيذ |
| 2. ثابت بعد التشغيل | أي فرق بيأرشف أو بيغيّر سطر `verification_state = 'approved_locked'`: `ROLLBACK`، و`boq.guard_violation`، ورسالة. ده حماية زيادة لو أمر اتفك قفله غلط |
| 3. توكن قديم | معاينة اتعملت قبل الاعتماد، والتأكيد جه بعده: بيترفض من الطبقة 1 |
| 4. الفحوص الموجودة | `findById` في كل route **يفضل** (لا حذف)، بس بقى مجرد رسالة بدري |
| 5. الطريق الوحيد للتعديل | `new-version` (2350، صلاحية `orders.reopen`) زي ما هو. بعدها الأمر بيبقى `review` والحارس بيشتغل عادي |
| 6. الكتالوج | `repriceOrderForCatalogChanges` بيسيب المعتمد أصلاً (BR:536 و587)، والحارس بيستبعده من الـscope |
| 7. الثغرات | G1: `/orders/intake` يقف عند الحارس، فالأمر المعتمد بيترفض. G2: يتضاف `orders.edit` |
| 8. CLI والـmigrations | برا النطاق، لهم حمايتهم: `ApplyGuard` و`--dry-run` |

## 5) خطة الاختبارات: Suite BB في `tests/EngineeringTestSuite.php` (بعد BA، سطر ~5673)
على `mipro_test` بس (نسخة `mipro_golden`: فيها 172 = 1,157,761.74 والسطر 1157 شغال). الأوامر الحقيقية بتتغير بس جوه transaction بترجع، أو من الحارس نفسه (معاينة). والتنفيذ الفعلي على **أمر اختبار** بتعمله الـSuite (عقد 4400023690، يعني 2026). والدخول بـ`hReq` زي BA.

| # | الحالة | الخطوات | المتوقع |
|---|---|---|---|
| BB-1 | إعادة حادثة 19:22 (172) | على مستوى الكلاس: `preview` بـ`run` = إضافة 3 صفوف (7,971 م ترابي، و4 و9 م بلاط) بـ`addTrenchRow`، وبعدها `calculateAndSyncBoq` | `301010201` قبل 2,604 وبعد 10,588. Δ مقاول = +527,827.06 ±0.01 (من هيدر 031). `big = true`. **ولقطة 172 بعد المعاينة = قبلها بالظبط** (السطور، والأرشيف، وعدد audit، والإجمالي، وصفوف الحفر). لو Δ اختلف، الاختبار يطبع السبب ويقف (ما بيتعدلش الرقم) |
| BB-2 | route A1 من غير توكن (172) | `POST /orders/172/trench/calculate` | HTTP 200، وصفحة فيها «معاينة» والإجمالي 1,157,761.74، و**صفر كتابة** (عدد audit والأرشيف و`stateHash` زي ما هم) |
| BB-3 | إعادة حادثة 19:07 (#74) | (أ) `suggestions/apply` بـ`item_code=307020002`: مرفوض زي الأول. (ب) معاينة «تطبيق الكل» على #74 | (أ) نفس رسالة الرفض، ومفيش توكن. (ب) كل سطر بقيمته، و`307020002` مش في الجدول، و#74 فاضل 2,576,651.26 |
| BB-4 | إعادة حادثة 22:04 (172) | `drawing-counts/save` بأصفار + `confirm_zero_counts=1`، من غير توكن | المعاينة: 1157 مش في «يتأرشف» (قاعدة batch 9، فاضل kept)، و`wo_drawing_counts` لـ172 ما اتغيرش، والإجمالي 1,157,761.74. ومن غير `confirm_zero_counts`: رسالة الرفض الموجودة |
| BB-5 | تأكيد ناجح (أمر الاختبار) | صفوف حفر، ومعاينة A1، وتأكيد بالتوكن | الفرق الفعلي (لقطة قبل/بعد) = `diff_hash`. و`boq.change_confirmed` واحد. والـflash فيه نفس الإجمالي «بعد» اللي في المعاينة |
| BB-6 | الحالة اتغيرت (توكن قديم) | معاينة A1، وبعدين `boq/{id}/update` لسطر، وبعدين تأكيد بالتوكن القديم | مرفوض «المقايسة اتغيرت»، والأمر = حالته بعد التعديل اليدوي بس، و`boq.change_refused` |
| BB-7 | النتيجة اتغيرت والمقايسة لأ | معاينة A1، وبعدين `trench/add` (ما بيلمسش المقايسة)، وبعدين تأكيد | `before_hash` مطابق و`diff_hash` لأ، فمرفوض «نتيجة التنفيذ مختلفة»، ومفيش كتابة |
| BB-8 | إعادة استخدام وتزوير | (أ) تأكيد مرتين. (ب) توكن أمر A على أمر B. (ج) توكن الأدمن بدخول مهندس. (د) تأكيد بـPOST فيه أعداد مختلفة | (أ) و(ب) و(ج) مرفوضين. (د) بيتنفذ **بالمدخلات المخزّنة**، والنتيجة = المعاينة |
| BB-9 | تطابق مع `boqSyncPlan` (3 أوامر) | معاينة A1 على 172 و74 و173 من غير أي تعديل | فرق الظِل حسب الكود = plan مقابل current. ولو `differs = false`: `noop = true` ومفيش زرار تنفيذ |
| BB-10 | الأوامر المعتمدة | اعتماد أمر الاختبار، وبعدين كل routes فئة A وB | رفض بـ`APPROVED_LOCK_MESSAGE`، ومفيش توكن ولا كتابة. وتوكن اتعمل قبل الاعتماد: التأكيد بعده مرفوض. و`/orders/intake` بملف اسمه برقم الأمر المعتمد: المستند اترفع، و**المقايسة ما اتلمستش** (G1) |
| BB-11 | `approved_locked` | أمر اختبار `review` فيه سطر `approved_locked`، و`run` بيأرشفه | `ROLLBACK`، و`boq.guard_violation`، والسطر فاضل |
| BB-12 | نظافة الظِل والأداء | بعد أي معاينة: `$pdo->inTransaction() === false`، وعدد صفوف `audit_events` و`wo_boq_items_archive` و`wo_trench_rows_archive` و`wo_drawing_counts` وإجمالي الأمر زي ما هم. ومعاينة A1 على 172 | ولا جدول اتغير. والوقت يتطبع (حد إنذار 20 ث) |
| BB-13 | تغطية ثابتة (قاعدة عامة) | قراءة `public/index.php`: كل route بينادي `calculateAndSyncBoq` أو `autoPrepare`/`buildBoq` أو `saveAndApplyDrawingCounts` أو `applySuggestions` أو `applyScenarioPreset` أو `syncQtyCalcToBoq` أو `repriceForOrderContract` أو `->addItem(` أو `->updateItem(` أو `archiveRowFromUi('wo_boq_items'` أو `applyCalcQtyToBoq` أو `addQuickSecExtras` أو `addLabTestItems` أو `saveAnswer` أو `acceptAllSuggested` أو `bulkAnswerNo` أو `addExtractedRows` أو `autoRepriceForCatalog` | كلهم جوه `$guardedBoqAction(`. أي استثناء لازم يبقى في قائمة صريحة في الاختبار نفسه. وده بيمنع إن زرار جديد يعدّي من غير حارس |
| BB-14 | الواجهة | صفحة معاينة BB-2 وBB-4 | الأعمدة (§3-5) موجودة، وبانر `big` في سيناريو BB-1، وشارة «متراجع من إنسان» على سطر `user_reviewed`، وزرار التأكيد شغال بـCSRF |
| BB-15 | الكتالوج (المرحلة 3) | `catalog/save` بسعر جديد لكود موجود على أمرين مفتوحين وأمر معتمد | المعاينة فيها الأمرين بس، بالإجمالي قبل وبعد، ومفيش كتابة لحد التأكيد |

وكمان: كل الـSuites الموجودة (A إلى BA) لازم تنجح. الاختبارات اللي بتنادي الـroutes دي مباشرة (زي BA على `drawing-counts/save`، وM على quick-review) تتعدل بحيث تعدّي من المعاينة للتأكيد، **من غير ما معنى الـassert يتغير**.

## 6) الملفات وحجم الشغل
| الملف | التعديل | الحجم التقريبي |
|---|---|---|
| `src/BoqChangeGuard.php` | **جديد**: snapshot، وhash، وdiff، وpreview، وconfirm، والتوكن، والـaudit | 280-350 سطر |
| `public/index.php` | closure `$guardedBoqAction`، وتحويل 26 route (جزء الكتابة يتنقل لـ`run(params)` بدل `$_POST`)، وG2 | ~60 جديد + 300-400 متعدل |
| `src/BoqPreparationService.php` | تقسيم `autoPrepare` لـ`parsePendingDocuments` و`buildBoq` (و`autoPrepare` نفسها تفضل) | ~40 |
| `templates/orders/change_preview.php` | **جديد**: قالب المعاينة الواحد | 150-200 |
| `templates/orders/show.php` (323) | JS الخاص بـquick-review لـ`needs_confirm` | ~30 |
| `templates/orders/tabs/review.php`، و`quantities.php`، و`boq.php`، و`documents.php`، و`partials/trench_frame_edit.php` | تغيير نصوص الأزرار لـ«معاينة …» بس. الفورمات زي ما هي | ~20 |
| `templates/catalog/index.php` | المرحلة 3 بس | ~10 |
| `tests/EngineeringTestSuite.php` | Suite BB، وتعديل BA وM | 400-500 |
| `EPS` parse* | اختياري: `ownTx` في EPS:259 و617 و730 و991 (تحصين بس، لأن التقسيم بيغني عنه) | ~16 |

| المرحلة | المحتوى | التقدير |
|---|---|---|
| 1 | الحارس، والقالب، والـroutes A1 إلى A15، وG1 وG2، وBB-1 إلى BB-14 (ماعدا 15) | 1.5 يوم |
| 2 | فئة B (B1 إلى B9)، وJSON الخاص بـquick-review، وعمود الموانع | 0.5 يوم |
| 3 | الكتالوج A16 وA17 (كذا أمر، وحفظ الملف المؤقت)، وBB-15 | 0.5 يوم |
| الإقفال | reviewer، وdry-run (ما فيش بيانات بتتغير، الشغل كود بس)، والنشر | حسب الدفعة |

## 7) قرارات للمالك ومخاطر
| # | الموضوع | التوصية |
|---|---|---|
| ق-1 | الرفع (A6 وA7) ما بقاش بيبني المقايسة تلقائياً، وبيوقف عند معاينة | **موافقة**. ده اللي بيمنع حادثة زي 19:22 |
| ق-2 | فئة B (سطر واحد) تاخد تأكيد هي كمان | **أيوه، بمعاينة مختصرة**. ده تنفيذ حرفي لـ«كل زرار» |
| ق-3 | حد البانر الأحمر | 10% أو 50,000 ر.س |
| ق-4 | عمر التوكن | 15 دقيقة |
| خطر | تضاعف وقت المحركات التقيلة (A5 على أوامر كبيرة) | يتقاس في BB-12، ولو زاد عن الحد، تتعرض «جاري المعاينة» |
| خطر | اختبارات قديمة بتنادي الـroutes مباشرة | تتعدل في نفس الدفعة (§5)، من غير تغيير معنى |
