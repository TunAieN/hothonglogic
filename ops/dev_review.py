"""Development diagnostics and scoped QA receipts; no release promotion or force."""
from pathlib import Path
import sys,json,time,hashlib,subprocess,copy,os,xml.etree.ElementTree as ET
import dev_policy as policy
ROOT=policy.ROOT;REVIEWS=policy.PRIVATE/'development-reviews'
SUITE='ManualPaymentReceiptTest|PaymentVoucherAmountsTest|CustomerFinanceSepayTest|OrderCurrencyWorkflowTest|PurchaseFeePolicyTest|PurchaseFeeConcurrencyTest|SepayVoucherMysqlConcurrencyTest'
CHAT_SUITE='AiChat'
CHAT_PATHS={
 'logistics-backend/app/Services/Ai/'+name+'.php' for name in ['ChatOrchestrator','ChatToolRegistry','CustomerAdvice','KnowledgeRetriever','ChatPresentation']
}|{'logistics-backend/resources/ai/knowledge.json'}
MIGRATION='logistics-backend/database/migrations/2026_12_11_000089_add_manual_payment_idempotency.php'
# Extending this registry changes this protected runner and needs a separate
# owner-reviewed runtime upgrade. It is not controlled by source or CLI input.
SECURITY_SCOPES={
 'purchase-intent':{
  'paths':frozenset({'logistics-backend/app/Services/Ai/PurchaseIntent.php'}),
  'suite':'AiChatPurchaseIntentSecurityTest|AiChatOwnershipTest|AiChatStaffPurchaseTest',
  'required_classes':frozenset({'Tests\\Feature\\AiChatPurchaseIntentSecurityTest','Tests\\Feature\\AiChatOwnershipTest','Tests\\Feature\\AiChatStaffPurchaseTest'}),
 },
}
RUNNER_PATH='ops/dev_review.py'

# Owner-reviewed, one-migration registry. No caller-provided paths/test filters.
SCHEMA_SCOPES={
 'notification-templates-091':{
  'paths':frozenset({'logistics-backend/database/migrations/2026_12_13_000091_create_customer_notification_templates.php'}),
  'migration_sha256':'c31cf26249e53ead47561bbb52b784eb5b8142d2c807b16fff1fcdd8813447da',
  'test_path':'logistics-backend/tests/Feature/CustomerNotificationTemplateSchema091Test.php','test_sha256':'88003d2aeebe77df928de64e3f6407b36955e937d19b9ce94472e8c985aae47d',
  'suite':'CustomerNotificationTemplateSchema091Test',
  'required_methods':frozenset({
   'test_exact_ddl_primary_foreign_key_index_and_compatibility',
   'test_up_down_preserves_all_existing_notifications_and_migration_repository',
   'test_foreign_key_restricts_missing_or_deleted_staff',
   'test_scratch_backup_restore_round_trip_preserves_template_contents',
  }),
 },
}
# Preserve already reviewed evidence without rewriting/re-signing old receipts.
# This exact baseline/runner bridge is part of the protected upgrade proposal.
# It is NEVER permitted for schema receipts or unknown runners/baselines.
LEGACY_REVIEW_BASELINES={'f8313dba734e9bdd9394533b77c1738e211c5e58162149ef8b7d29908965709a':'cd039651c9452f8c907e9b77c607801d49c6a637b0fd4762ac529b0d01be4d8a'}

CONSIGNMENT_APPLICATION = {'admin-panel/src/app/routes.tsx': '03f23fb5e5add2bef3d6fa84f14c6bd644ff02d0d59ecc218425286095238344', 'admin-panel/src/graphql/orders.ts': '00a33b88ca6ec8ee494499c485445d7cb373dac9fff716098ac317a618793d11', 'admin-panel/src/layouts/admin/sider.tsx': '2a7a42a6e7c1c103e74cab32c78239066537dc6dfb208c14d4004833b024b831', 'admin-panel/src/pages/china-warehouse/components/AddPackagesToBatchModal.tsx': '9ab1e126835e4a62259f8d33adcb81966a97e41257add5aaa71d0c5f2ec9d19c', 'admin-panel/src/pages/cn-batches/MoveConsignmentGroupModal.tsx': '601ef2d3be3bd43e27870f4840e31abe97f0f276190cfd10021823ef7116a4e7', 'admin-panel/src/pages/cn-batches/index.tsx': '12de5c2f2ad9475240c9d627ba42b923746c9b13f6c7e3a7f5ee12434fc73666', 'admin-panel/src/pages/consignments/api.ts': '72558e9c3f065904a4808ce28446635488297be6ae1eb292c85a381c6345e5a9', 'admin-panel/src/pages/consignments/index.tsx': '212b60c0bb17abb9fcf14cf0bb5f0b0ecbdd15291e3f3fe3b10c43580946f129', 'admin-panel/src/pages/external-orders/ExternalOrderCreate.tsx': '5956a97caa5b6d00d27bf000b6b205f2d74fb91e99b71118839bf4071495d653', 'admin-panel/src/pages/external-orders/StaffValueAddedSelection.tsx': '69082bd36b2631fcb8fccb58afbc3077a87edd510d78438409afa2218eb04023', 'admin-panel/src/pages/external-orders/externalOrderDraft.ts': '9647d5f2d39e7aaf3c56a508ee05c96abfd918ac1cfbe6617d03af5f8726409f', 'admin-panel/src/pages/external-orders/staffCheckoutApi.ts': '8647e1da4a357c16977a9a503e95ee8aed7b8587dea11f09ef4b50e5a4167247', 'admin-panel/src/pages/lookups/index.tsx': 'bdcecaaf990b9b8141bb4573fd1ddf780fc8f18ed7cf0d738bc2172691ce90a3', 'admin-panel/src/pages/orders/list.tsx': '4f8a142ee723c8c1857488191f093f07cfc6d9b43b450f2eb221b25460d339c7', 'admin-panel/src/pages/payment-vouchers/api.ts': '4b5038e55e8e3a4737578ed2de2813ed65f5ebc48db2729b99010e262b9fa4bf', 'admin-panel/src/pages/payment-vouchers/index.tsx': '67528c844a14a2bd77992228bd56dd1e48902cd62ee6fe703aaeaf6470431fcf', 'admin-panel/src/pages/payment-vouchers/show.tsx': 'a51c9c512d89639b7b779f286fb3b04ae1743bb802557f48bcede9e12922eb09', 'admin-panel/src/pages/payment-vouchers/types.ts': '290f6a4e65703616289eb33a7f94d8e409764b6eb759ec69e0c77f476bbada1e', 'admin-panel/src/pages/revenue-report/ReportCharts.tsx': '59d28399bdff9e5482f00ff09904bb501b0fc67410f48619479044036343610d', 'admin-panel/src/pages/revenue-report/ReportFilters.tsx': '2123ca05c7f03881c57cf29498dbff6de8e6974dfd3fb85d5eef8593099e9c15', 'admin-panel/src/pages/revenue-report/api.ts': '0def14a98d3baed01e4e8dcdec1897dfc0d05994ba1a57c34654bcac9285b5e0', 'admin-panel/src/pages/revenue-report/index.tsx': '2bb8796a5684e0eb0dd9add20610c2ffe0d8e3a8aaa2a590c4b5f316ccba5a9e', 'admin-panel/src/pages/revenue-report/presentation.ts': '32b38eb74be3ad12fc7821a5c85f2c962f1610cdba8b0be69726b9c68a02174a', 'admin-panel/src/pages/support-center/ConsignmentChangeComposer.tsx': '4d9c67adc64cd1c0c520d03649edbe99dd1bf7575bef58950d23d475fc960413', 'admin-panel/src/pages/support-center/FinancialAdjustmentPanel.tsx': '995cad11101691d552b96a304c76a98798497ce96c28ab0c156e506f61ab6071', 'admin-panel/src/pages/support-center/PublicPlanPanel.tsx': '29fef4b491313e39379f73c17dec3e0997a830de962c60d95ac21f1c474d44fe', 'admin-panel/src/pages/support-center/ValueAddedChangeComposer.tsx': '4c499b486c1a939228880f2853d75e7150aff08960f0fcc37bf5c8c9f7059ebb', 'admin-panel/src/pages/support-center/api.ts': 'fe0c8e90a0253bf873fa3b3837ba73fab2528a68bf6799ffb80ebb8daa71ad52', 'admin-panel/src/pages/value-added-services/index.tsx': '90a9d75d2f6377b86c76947d0d42fe8fbe14d9799036f30080c9414108ddf934', 'admin-panel/src/pages/vietnam-warehouse/api.ts': 'd795180011496488a6cc61507f522d1bd8afebbbea5e84fe48b4d7133e41d1cc', 'admin-panel/src/pages/vietnam-warehouse/components/BatchInfoModal.tsx': '2add97934dd9ed145ec240a7722ef63407a24ed9ebe320d2ad34089e83c5786e', 'admin-panel/src/pages/vietnam-warehouse/components/BatchReceiveCard.tsx': '5d2c8097202264ac3085a6411b2c83be4900e32097c463a41cdd93a541ae9dba', 'admin-panel/src/pages/vietnam-warehouse/components/ReceiveBatchModal.tsx': 'dcbc3eef00a9281ca1a7801c7bbd655b609c3a015f4ba56856d77ef22e34dc86', 'admin-panel/src/pages/vietnam-warehouse/components/VietnamWarehouseFilters.tsx': 'b601d92f192b909fb16b1f9b0d20d5c30b23043696acb97aced0c0e5aac0a79c', 'admin-panel/src/providers/dataProvider.ts': 'b775199db306c093b6d0cc5ff5a93f22f5c91c25a2aa0c2264b56680b5b7cb52', 'admin-panel/src/shared/types/order.ts': '61e26f0039cea051d3adac789058cec2b97e8ca9e2484b9e90c22f34a604b21c', 'admin-panel/tests/ghnVoucherQuote.test.tsx': '8e0699aba9b6d8e5e62900cc24d127267dda16c124a85596b21ab4959a5da6f9', 'customer-web/src/api/customerPortal.js': 'eebd66d599d6b50a03520968851c63c6ad5ced030ff992c35280d6eb90578800', 'customer-web/src/components/customer/CustomerAddressBook.jsx': '2db89835614a4330b7e613678dedf8e9cc25d8c7711ffa44e2a5c4e784568d3a', 'customer-web/src/components/customer/ServicePriceSummary.jsx': '2a92f312290ee9a3ea6293cf85684fe0ca876877bead3280c95f85a0204e74b0', 'customer-web/src/components/customer/ValueAddedAdditionalRequest.jsx': '56f8b734b887412107edf36808524aa17313d5b4d37a16925e96d75c08ef9960', 'customer-web/src/components/customer/ValueAddedItemScope.jsx': '4f76a6b807dd548969be93bf3252967dd0071ae539b6050ca4a3619760f296c7', 'customer-web/src/components/customer/ValueAddedParcelConsent.jsx': '8b8c7a5058bb9c7d1ce779e61a016c0806d77c0a69f132f62b260f91f4a42f01', 'customer-web/src/components/customer/ValueAddedSelector.jsx': 'e287aa4545ae9daa3d1ed1ab82a096b5b2aed48158a0e0dcfcf714a3bd2ba18b', 'customer-web/src/pages/customer/ConsignmentEstimator.jsx': 'bcd22c01625f7a5a4d87d39d3bf2a145ce277cce1240c142d701315c0dd217c2', 'customer-web/src/pages/customer/ConsignmentManagement.jsx': 'e789aaf5db23bfbace7eaf07e3cbaaa176bf9e05e4db527989e7e90f68bd71bd', 'customer-web/src/pages/customer/ConsignmentManagement.test.jsx': 'e29cc61cc637726cd715af71d55edc2ede8c41e9e14ecbed26ff79af1ff5a4c8', 'customer-web/src/pages/customer/ConsignmentPlanSummary.jsx': '714141edff18ac13ebf42418cfc18184e6465445a77d9f80624835d3cc2c3db5', 'customer-web/src/pages/customer/ConsignmentPlanSummary.test.jsx': '2deaf3fc89473315b5cdd30b7e08aa92df98f64bcafb934a77c29f462c0de556', 'customer-web/src/pages/customer/ConsignmentWorkspace.jsx': '6741b2ea4950842173eed1407fe1bcb7ec6c6cb1e22861a434496b1d21eb6bd2', 'customer-web/src/pages/customer/ConsignmentWorkspace.module.css': 'c975be6e1987a394f9db9855f19a814a0a61f3df9450264ff51a99df206b194d', 'customer-web/src/pages/customer/ConsignmentWorkspace.test.jsx': '70aa4cc5128e6e478dd8922a7ec0f5f181dd70af59a774697ac65c0e039a2a43', 'customer-web/src/pages/customer/CustomerPortalPage.jsx': '09e4ce8e1d77a714129459db597fc2697a6da424b6b6ebf7e62c4e9d4deb6f97', 'customer-web/src/pages/customer/OrderPurchaseDetail.jsx': '72b565f8738b8a8726cb9041782da328105dccf5f0077f03af27d7dcd34bba17', 'customer-web/src/pages/customer/OrderValueAddedResults.jsx': '084e1c9c51a7890ccbecfe29a8732cb1e13d85302de8e32ce633073195cf3e44', 'customer-web/src/pages/customer/OrderValueAddedResults.test.jsx': 'c06e91f74fa90cbdfcc0adc6eea9ce6189f9821133950987150dba0887b14ae1', 'customer-web/src/pages/customer/RealCustomerFinancePages.jsx': 'ed44b51e699932c7d1daf0ae0942f614782a2ac099865c9cd00824dd4b878808', 'customer-web/src/pages/customer/RealCustomerFinancePages.test.jsx': '0dcdc036bf18de2b20f6089264e246d653ddd13ab1a48eeb8ce3e3e48595a029', 'customer-web/src/pages/customer/RealPurchasePages.jsx': '95c0b994dbd1ef78cfb400df87366099afe0f9f42ff5079fc071440be481773e', 'customer-web/src/pages/customer/RealSupportRequestsPage.jsx': '9b2f63d84ad6f722f0d64caec6615ce1ec842f0acf10d92492c39e8536da8e9f', 'logistics-backend/app/Console/Commands/BackfillOrderCurrency.php': 'a31980f0a4e5f2e7491e908c4ee07d515e817e0af5dccac944ff9edde9a58b28', 'logistics-backend/app/Console/Commands/VerifyPaymentDomainMigration.php': 'becc924e9fdebb375c7845385b15ea16c5435f64af14a06005c72d0e86749339', 'logistics-backend/app/Exceptions/CnPackageWarehouseException.php': '0b44dd4140a3343a39c324e53e8930f968767aac74bd6a7fba8651d1823bbf5e', 'logistics-backend/app/Exceptions/ConsignmentSettlementException.php': '67936d549349e115524b1673491df9d25ce5ac54f06ac3ca9b0b062544b5bf79', 'logistics-backend/app/GraphQL/Resolvers/CnBatchResolver.php': 'fa3f42c82a5f7aee6a6e8d3cef9281f388606c12ce21d7313756e64161fe2ea4', 'logistics-backend/app/GraphQL/Resolvers/CnExpectedInboundResolver.php': '7ec291c1a3bd76a4e6b2b1994fe8847382039f7acfe8195307bf8d1c4926fde1', 'logistics-backend/app/GraphQL/Resolvers/CnPackageResolver.php': 'dd10b971d00aa1e9f8502eee3d59804840b80c20fff34da380cff4c778fea7eb', 'logistics-backend/app/GraphQL/Resolvers/CnTrackingPurchaseLinkResolver.php': '93e066d63e49019b8ba7e3bc31f92e1ab144d6601922debc4aba8d531ab3108e', 'logistics-backend/app/GraphQL/Resolvers/OrderResolver.php': '4ca1d0884bfae2cffe1e841d54c00ae3ab92967bacdabd4fd1a40065c18d9e18', 'logistics-backend/app/GraphQL/Resolvers/StaffOrderResolver.php': '4848ee45c37deb0742e6f493c5c212dccfff563c432e5de7e616f6e772b31733', 'logistics-backend/app/GraphQL/Resolvers/VietnamWarehouseResolver.php': 'f99e7e2b011855c5137165189ba8a45c0e6e19036db4731d6986a69335122e52', 'logistics-backend/app/Http/Controllers/ConsignmentController.php': '2beb98f32ac93b34716a7279008313b0d5560728f59d27776bf910d5c3166407', 'logistics-backend/app/Http/Controllers/ConsignmentOperationsController.php': 'e5d522b11f90b9ce39e473a76e84f2a79c4bd32f0dd4798066f1cfcd83f439dc', 'logistics-backend/app/Http/Controllers/CustomerFinanceController.php': 'ea00adf4095601ac7fb012ee6486b642bb9e26222788b290b0c346f65cca065b', 'logistics-backend/app/Http/Controllers/CustomerPurchaseController.php': 'b8993657ab4e7b0d0df01f08d6aaec113ce5fe019fc83e4eb1f29ebc9f080608', 'logistics-backend/app/Http/Controllers/CustomerValueAddedController.php': 'c07db675250235db7e4653e64c15dc55c0786591d31f06657d54d81b7cb641fc', 'logistics-backend/app/Http/Controllers/SupportCaseController.php': '6179d719465df229858aec60cdf04c4c47a636a1e3dd9f35320c809b31d6e555', 'logistics-backend/app/Http/Controllers/ValueAddedRateController.php': '7eb67902d602e21d238d7a69fa02d30789126b29d8f7897a8721e964e18049c4', 'logistics-backend/app/Models/CnPackage.php': '678de665d9f7af486bce63ca91bf786243c47748f6d90da8c8752a3f569addbc', 'logistics-backend/app/Models/CnPackageItem.php': 'ef3a0e4dc0a652b627e8e442ce8fceed3bbb53cf01de83c8f6f406a33ce94b36', 'logistics-backend/app/Models/CnPackageMeasurement.php': '51ac32a69c611e505fd7020ab0a10b32b0893e693867a44fcb69893db45b469b', 'logistics-backend/app/Models/Order.php': '884ecbf9752828d733e44520509c83dd0ceec7f9b7b8899f9e8bccf39626b126', 'logistics-backend/app/Models/OrderConsignmentDetail.php': '413fc9189e10dd8906d2bcab663b44f13b30375e1e72fa2bb5757df76dfc361a', 'logistics-backend/app/Models/OrderItem.php': '55ab60aba88aa5a7f56eea0e20a5e682dcd8efa28a2c3ef77305807f1cfe3dba', 'logistics-backend/app/Models/OrderServiceChargeLine.php': '91b0f1041606acca6bfc22178441c0440e4841f5a3aa75b9ec5097a156de64b4', 'logistics-backend/app/Models/OrderServiceRequest.php': '8d911dad74e631b02af05fcc53d2f208b6fa0eecb133bfbfeb96454c88c6510c', 'logistics-backend/app/Models/OrderServiceTask.php': 'a0c4f40ea8f57be25fb4fc86e62cdffa5d5b38dc061d7ae2074b6c3d18c845e3', 'logistics-backend/app/Models/PaymentVoucher.php': 'dffbaa62c6649faa4a9e40c31e68eb5ef89ce7f6d0732bea9dd9437b94bde3d1', 'logistics-backend/app/Models/VnPackage.php': 'ab952ddcb69cb2ddd30b11f028c56d58702201928f127bf39bb323ea497eb632', 'logistics-backend/app/Services/Fees/InspectionPricing.php': 'f99f5e92a3c7e977913234b6d4aea3fb53247b80c3673cf5cb880a3a1c29349f', 'logistics-backend/app/Services/Fees/PurchaseFeeService.php': '1f517d3d67fbfe5687d4675b10e29e95c6e6784c6a7c65932a73cf8b9d1e2d1a', 'logistics-backend/app/Services/Fees/QuantityFeeCalculator.php': '0ec462cee1ee21437290e9287b0939085b76a23d7fd9b470c3bbaaf4df9531a6', 'logistics-backend/app/Services/Fees/ServiceChargeBilling.php': '2e0f249385aa0d2f5facf75154fae7c8110cd82cfd4abea9e9a14cd3a5c54927', 'logistics-backend/app/Services/Fees/ValueAddedCustomerView.php': 'a99cf4ba0b742a716ec473814e4dc8e8ce768f1a2507f09fd02be4e9e3859136', 'logistics-backend/app/Services/Fees/ValueAddedService.php': '9c29ec929df3f6d8123079d605c1fc75b665bc467145c4c0c4f07a3f7cc79692', 'logistics-backend/app/Services/Finance/ConsignmentFinancialSnapshot.php': '19253e4b96223f8f9baf3343d285944130cac7148c1acd5aa41d6ce7141f48b8', 'logistics-backend/app/Services/Finance/FinancialAdjustmentService.php': 'd84e40e0cf6a8d251bcda380eb617d84c86a49d4d0cadf6bb112aa0cd6691760', 'logistics-backend/app/Services/Finance/FinancialCancellationService.php': '640d112378933c7ac95b565797b31428db84fad57c4629201a0d07c7a5b162bd', 'logistics-backend/app/Services/Finance/FinancialPostingService.php': '7151ec5baa4e6588c150f0a560f3b192161c9b3b75f5efae6ddacd8bb38c2cd9', 'logistics-backend/app/Services/Finance/FinancialReadService.php': 'ff3490998db841f58d79d0a86862c35f4b416c4db127244674223dcf9c27d442', 'logistics-backend/app/Services/Finance/FinancialRefundService.php': '2babe6f20e87a525ffd1d7f15f3240c370dc7bf65267634ddfbb1bf28f94fd20', 'logistics-backend/app/Services/Finance/FinancialSnapshotFactory.php': 'bb8455f38263a5a12e961203b983ca35a1628f6801e571c602f54865d0acfcd3', 'logistics-backend/app/Services/Finance/LogisticsAdjustmentPolicy.php': '6867b55f11d6ed4786521cd76fe2d17efbfb9519ff78bfdcde363c47c5251c89', 'logistics-backend/app/Services/Finance/PartialPurchaseSettlement.php': '02632935b077c5be0097af3054e3d5de7966f8fcf8bc4e30f5461e82af25059a', 'logistics-backend/app/Services/Finance/PaymentAllocationService.php': '7d66cdf8192cf16251bebc6334d67f20a202901b17a01b5f8b0e0b7508269184', 'logistics-backend/app/Services/Orders/ChinaPurchaseShipping.php': 'dbf6260268a101d459ddc07ace3237a4ad2a14fc32a15fb5a9e8f6fd9a5e292c', 'logistics-backend/app/Services/Orders/ConsignmentAccess.php': '16fce2cdd1879cd343088eb2f27bf426a6e8b184f3d015298b5aae0ad67c63b2', 'logistics-backend/app/Services/Orders/ConsignmentAmendment.php': 'e8d10d15c557f6798b313ea24e69bbe63af136b22396ead239a5f5306e0db248', 'logistics-backend/app/Services/Orders/ConsignmentDelivery.php': 'cdce0bab5d40b2d87c09bbeebf21a2977c35f040ff0a936285de600e8457122b', 'logistics-backend/app/Services/Orders/ConsignmentEstimate.php': 'd05cfa0f943c00273a64a3f63c6b058b50e94937e3a69cfd3e3b3ea69512315d', 'logistics-backend/app/Services/Orders/ConsignmentIntake.php': '5c6922066be8cf39c712f743601466de86d6f834cb75977bf6e338d467a3991e', 'logistics-backend/app/Services/Orders/ConsignmentNotifications.php': '721b7ae50d3fc73afba2b7b11355da2ff1c72efdd416eb3ea57f186ec8cdccc1', 'logistics-backend/app/Services/Orders/ConsignmentReadiness.php': '5777345c6be9dde19d840c609d1b9c409635eec5bea8fb3d7da2694e325dbc07', 'logistics-backend/app/Services/Orders/ConsignmentScope.php': '66b5a7e2e54ee37c3da01c19b72dc360d5e0ca9abd5b8e7e75bc2daebbd85d32', 'logistics-backend/app/Services/Orders/ConsignmentSettlement.php': '59e7b14975ccf8fb3f3fbbd0ce34dd4204701a2e6ca4c415af50d33367727b49', 'logistics-backend/app/Services/Orders/ConsignmentStorage.php': '0639876d9ee2ac00ddef70448e28f8732e20b521026c2bf8bb6ca79d3a4a14dc', 'logistics-backend/app/Services/Orders/ConsignmentTracking.php': 'ba258fe1fc658a4526801f609d3528eae96e3497d7d0d9e5a6b441a7425f09f1', 'logistics-backend/app/Services/Orders/CrossBorderShipping.php': 'dc169ccec2cd108ee448ad82d259e7d3355f0b7d2a93a22b21a02a89820fe0ec', 'logistics-backend/app/Services/Orders/CustomerPurchaseRequestService.php': 'c3147d6bd0a3554b8a45bebfdf30e5d65bf0c1f2c7169a322c19d0f5a4770c44', 'logistics-backend/app/Services/Orders/OrderDepositPolicyService.php': 'c8fd4ab574373d6810cfbaf374596598e52724c28a3cb115b7e0188d4b3b6590', 'logistics-backend/app/Services/Orders/PurchaseOwnershipService.php': 'c59631db9a553544b18ceef5efc84f2c7535b99f014fa38cc4984ea44cca9b13', 'logistics-backend/app/Services/Payments/ConsignmentShippingDeposit.php': '7ac4783e1bf75bbe1b2155f7c4280cfb7c2bca2f267099d2881b46e86d6589e6', 'logistics-backend/app/Services/Payments/CustomerFinanceService.php': '9ba78f7f7d0cbe131784cea917c3cb49aed7406e67fc970cbc5290d390859c27', 'logistics-backend/app/Services/Payments/CustomerNotificationService.php': 'd85035b94f8eed36a734dd6036850ea7af904ca698409852a2fece4aafaaff12', 'logistics-backend/app/Services/Payments/DepositPaymentAutomationService.php': 'b36127d754e0c4a3b9b793820caeb51f446df46d05057eb62483a715934fd7b6', 'logistics-backend/app/Services/Payments/PaymentCollectionService.php': '1c56f2bbbe62a6ab616f6e0d34c503e174cc9677e4cba2cc7a00e0dcee2138de', 'logistics-backend/app/Services/Payments/PaymentVoucherService.php': 'f4556ecf7e823f130d57eaafff4cf580759bb4c978d0f66d7d271e344251c279', 'logistics-backend/app/Services/Payments/SepayWebhookService.php': 'eda60d84a757094d10884bdb1584684c347eab59b9c97801f3b1cab228e4877e', 'logistics-backend/app/Services/Payments/VipCodPolicy.php': 'f3a92b4f72646e0abf0f7dab76f34358348bd0c590b0260eb912fe17e48b40d3', 'logistics-backend/app/Services/Reports/CashCollectionReporting.php': '7b8aa71cc0914ee9cf223f2f50c974a44348e81e664cb8ba304f77b75d4ed7c0', 'logistics-backend/app/Services/Reports/FinancialReportScope.php': '6617f0d98d90d4f0eaa614e98f012ea870e76998588d984a485cb0706fed2bac', 'logistics-backend/app/Services/Reports/FinancialReportService.php': '16e0de24d8661c1d5220749c6052bd11f18f447a2253ae5408b7bd82479a4784', 'logistics-backend/app/Services/Reports/SalesReporting.php': 'e54d96a9417ce5cdc1a8cf91189c2e7383fa164905c47d7f45c6ae553ce00076', 'logistics-backend/app/Services/Reports/ValueAddedReporting.php': 'd0ed57ce338c3e9cface378cd5a23889cb3ca3ec1f0256b31c88e240dcff1e28', 'logistics-backend/app/Services/Shipping/GhnStagingDispatchService.php': '15961b924e392a0e2c3b9c2b3b6ca39c9684b666b56260755186d4d8ca51ccf4', 'logistics-backend/app/Services/Shipping/ShippingTaskService.php': 'ccb94494461fb809da58d57fca736d171b7ce65a83bd628bcec4c70f1fef2a0b', 'logistics-backend/app/Services/Support/ConsignmentAdvanceRevision.php': '735789a222a9eb34bbcfce6e8e23798af085273d8cfc51c58069cc0b91493289', 'logistics-backend/app/Services/Support/ConsignmentChangePlan.php': 'a24075aaf5e12822971fe3835930c03c3889c9f2f3867cd0ad8866647c43877a', 'logistics-backend/app/Services/Support/SupportPublicPlan.php': '766692451790d39237d6aa6b6756804d66b75fd5dc49d4f312ed1f9b089795c4', 'logistics-backend/app/Services/Support/SupportRequestContext.php': '793b72df90061a123fec63e73734f791767840c1c53098ce44a0a6fe9819ee90', 'logistics-backend/app/Services/Support/ValueAddedChangePlan.php': '4136e52219ddab96fcd530f7c79b448a77ec1ff53f9c52a606799f6b44fdcc22', 'logistics-backend/app/Services/Warehouses/China/ConsignmentDispatch.php': '8d029ece9afcb0188436da69c129149ccf0ebc5c54a859654b4c76457dc12c6f', 'logistics-backend/app/Services/Warehouses/China/ConsignmentReceiving.php': 'be21c504e8a8e1711cfdf7a197c0b98df33fce2bc3196c0396b48b4177d9c0f1', 'logistics-backend/app/Services/Warehouses/China/CrossBorderBatch.php': '05d9590a1fed76b3e68eeabcd0bb681ce10b3039f739fdd10b2947a36868cd2a', 'logistics-backend/app/Services/Warehouses/Vietnam/VietnamWarehouseReceiptService.php': '570762bcf4a2e8aa1b1bbbff89991c1d9b41ae50e683c626025d7d1ccf19f3bc', 'logistics-backend/config/consignment.php': '9fadd5578f7cc827bfa0a9fd3f30289ed5c6ffef61b764c7ec7f2091df9679dc', 'logistics-backend/database/migrations/2026_12_14_000092_create_consignment_and_value_added_services.php': '537086a0f71fb837d2e2b5fe263b77c5d2aa77898be7a9bd281c2379bb3b6f0c', 'logistics-backend/database/migrations/2026_12_14_000093_link_service_charges_and_shipping_deposits.php': '19bde674421fddbac27ebd779c5569e512a0e183995594cce0055f95eff9f86b', 'logistics-backend/database/migrations/2026_12_14_000094_preserve_cancelled_service_generations.php': '6906ea285dd6d216b38ea11bade363d6c314946a21e52347742ef045fa1a8131', 'logistics-backend/graphql/orders.graphql': '8877bd52d1457d7da6500427bcfd5e1ed3a35c16efc282e8ff14143bcc9302b3', 'logistics-backend/graphql/payments.graphql': '06541d2a30c9f943c71eaa7f2a18a1344f417568e2e7434dae43ebf72c8fef6f', 'logistics-backend/graphql/reports.graphql': '6f7538edf53285153b055a277c1a13cd922c2faa1d333efda4ab788ac807f2d0', 'logistics-backend/graphql/schema.graphql': 'd5b74f266a2774530ea0d31958680ccad1897d6b65988376be13d98a1d66b81f', 'logistics-backend/routes/api.php': '2f870daabe1e7b54ee90887bf7c6927789a2b2096ebfabbd602ac7f446bac217', 'logistics-backend/routes/console.php': '362f550053cf4e4a3b15b26c2583d1561fc3b18fa339497ce225ab3b7b4e33d5', 'logistics-backend/routes/web.php': '1d7a50384b38b037081eae62b539878f2df1c6851210fd90af2fb826d50261d5', 'logistics-backend/tests/Feature/ConsignmentBatchConcurrencyTest.php': '35a13b7f6e1c11122a576f0f7d0e7f26363fb582207b15fed782f458c0a3a149', 'logistics-backend/tests/Feature/ConsignmentVasFoundationTest.php': '4b5a2ff49d3bfccdb9c229ff6447531f835f294a76b797d263f73b45b4a461d6', 'logistics-backend/tests/Feature/CrossBorderFoundationTest.php': 'aa0ba42f664897b89bf8c4cf1ab7233895f2f74e825cf5fadf66f3fed7783c03', 'logistics-backend/tests/Feature/CustomerFinanceSepayTest.php': '8aaa8b727d7d021a98f860f3a71f4c982c5b7a02ad52ca388840c9b8f0d48ed2', 'logistics-backend/tests/Feature/FinancialRevenueReportTest.php': 'a4e254881f7b524de3b0bbf9aab8dd6e9c2f43447f3edcea2aa490e4a44c9e6c', 'logistics-backend/tests/Feature/OperationsLookupTest.php': '9b6840aa0dc60cb4fe811aa2ab4f246b90cd725e07030fd3e5dda36c559bfe3d', 'logistics-backend/tests/Feature/OrderCurrencyWorkflowTest.php': '272305b2a9d5690f497e54ae61ad5f8a1feea8ea76cf31ce0464c181e7271296', 'logistics-backend/tests/Feature/PaymentDomainVerificationTest.php': '1d5be99b31f0e3c79d6e107620e822c9f1e08f6f137099346568cdb5ba2fa682', 'logistics-backend/tests/Feature/PurchaseOrderIntakeTest.php': '6045a71718474da7088d54bcc820ea11d7eea19ee6873c5e65f5039f9662dbe2', 'logistics-backend/tests/Feature/ShippingRateWorkspaceTest.php': '4dc980a6f79dfabbbdcd0025266b5faca8b6802c7aeb3dee3a4f722deea9c1f1', 'logistics-backend/tests/Feature/StaffOrderCheckoutTest.php': 'f4db5d6a3c2ba3df305e21dca98ce6d123e19bc85e5d9c3e7986db5cc1f14dee', 'logistics-backend/tests/Feature/VietnamWarehousePartialReceiptTest.php': '9659d5d7c208924ec8abff85697ba4ba78e7dccb505aba66ef06b1339cedc9eb', 'logistics-backend/tests/Unit/QuantityFeeCalculatorTest.php': '50d755f64ab4cb4d87bce0ba8a46f3fc06be28ea46999b1eb1ef0ff24ce2d582'}
CONSIGNMENT_PROTECTED = {'logistics-backend/app/Console/Commands/BackfillOrderCurrency.php': {'before': 'd0846d21f7dcbae14bd0d4a764aacd6997913eccc00c03ddde3029b9a4b0c870', 'after': 'a31980f0a4e5f2e7491e908c4ee07d515e817e0af5dccac944ff9edde9a58b28'}, 'logistics-backend/app/Console/Commands/VerifyPaymentDomainMigration.php': {'before': 'e95c9e8e2ecc4a99d7b215113607ea0c212a47b4fd95eade413feac2b98a3d46', 'after': 'becc924e9fdebb375c7845385b15ea16c5435f64af14a06005c72d0e86749339'}, 'logistics-backend/app/Http/Controllers/CustomerFinanceController.php': {'before': 'f420a54b08d5e1f312dac680b56ef9fe229fc0ecf0af0ff8d0f3595a6c16b704', 'after': 'ea00adf4095601ac7fb012ee6486b642bb9e26222788b290b0c346f65cca065b'}, 'logistics-backend/app/Models/PaymentVoucher.php': {'before': '000c6f7d0e4daf25dad4b49c5f5176a9844eede99b19ee79b062a809474f8ba4', 'after': 'dffbaa62c6649faa4a9e40c31e68eb5ef89ce7f6d0732bea9dd9437b94bde3d1'}, 'logistics-backend/app/Services/Fees/InspectionPricing.php': {'before': None, 'after': 'f99f5e92a3c7e977913234b6d4aea3fb53247b80c3673cf5cb880a3a1c29349f'}, 'logistics-backend/app/Services/Fees/PurchaseFeeService.php': {'before': 'c9a4085beddc4f359e3f5ace7da5ec7dfef2fc20d0ec70414199e3c003cab468', 'after': '1f517d3d67fbfe5687d4675b10e29e95c6e6784c6a7c65932a73cf8b9d1e2d1a'}, 'logistics-backend/app/Services/Fees/QuantityFeeCalculator.php': {'before': None, 'after': '0ec462cee1ee21437290e9287b0939085b76a23d7fd9b470c3bbaaf4df9531a6'}, 'logistics-backend/app/Services/Fees/ServiceChargeBilling.php': {'before': None, 'after': '2e0f249385aa0d2f5facf75154fae7c8110cd82cfd4abea9e9a14cd3a5c54927'}, 'logistics-backend/app/Services/Fees/ValueAddedCustomerView.php': {'before': None, 'after': 'a99cf4ba0b742a716ec473814e4dc8e8ce768f1a2507f09fd02be4e9e3859136'}, 'logistics-backend/app/Services/Fees/ValueAddedService.php': {'before': None, 'after': '9c29ec929df3f6d8123079d605c1fc75b665bc467145c4c0c4f07a3f7cc79692'}, 'logistics-backend/app/Services/Finance/ConsignmentFinancialSnapshot.php': {'before': None, 'after': '19253e4b96223f8f9baf3343d285944130cac7148c1acd5aa41d6ce7141f48b8'}, 'logistics-backend/app/Services/Finance/FinancialAdjustmentService.php': {'before': '93ec441ce484492cd08bc98da97f1594b1e15c18914432adc4226b52bbe176d8', 'after': 'd84e40e0cf6a8d251bcda380eb617d84c86a49d4d0cadf6bb112aa0cd6691760'}, 'logistics-backend/app/Services/Finance/FinancialCancellationService.php': {'before': 'ac8e1f63d46ded11153538727d6075f383ccf9fdd09d4896dd121d8f374d8d97', 'after': '640d112378933c7ac95b565797b31428db84fad57c4629201a0d07c7a5b162bd'}, 'logistics-backend/app/Services/Finance/FinancialPostingService.php': {'before': 'ad40688deb5901e86a53aa107c14c638e8f240c3aeaebb8cc320b528b4a27af4', 'after': '7151ec5baa4e6588c150f0a560f3b192161c9b3b75f5efae6ddacd8bb38c2cd9'}, 'logistics-backend/app/Services/Finance/FinancialReadService.php': {'before': 'c8515a4ca2eb398fd34864e779af8835a905167aea4b6dd7dfdcd1a6591698cb', 'after': 'ff3490998db841f58d79d0a86862c35f4b416c4db127244674223dcf9c27d442'}, 'logistics-backend/app/Services/Finance/FinancialRefundService.php': {'before': '331f07bcfcce13f3cee736553d6800bbdd7e3a1b96ab0d4c74c685297be56f8b', 'after': '2babe6f20e87a525ffd1d7f15f3240c370dc7bf65267634ddfbb1bf28f94fd20'}, 'logistics-backend/app/Services/Finance/FinancialSnapshotFactory.php': {'before': 'faa769e399c79cce6171cf158de61bfe01a91358ab2a67b6d4a98a1ed66619b4', 'after': 'bb8455f38263a5a12e961203b983ca35a1628f6801e571c602f54865d0acfcd3'}, 'logistics-backend/app/Services/Finance/LogisticsAdjustmentPolicy.php': {'before': None, 'after': '6867b55f11d6ed4786521cd76fe2d17efbfb9519ff78bfdcde363c47c5251c89'}, 'logistics-backend/app/Services/Finance/PartialPurchaseSettlement.php': {'before': None, 'after': '02632935b077c5be0097af3054e3d5de7966f8fcf8bc4e30f5461e82af25059a'}, 'logistics-backend/app/Services/Finance/PaymentAllocationService.php': {'before': 'c233c90cc5f04475694dabed8764e9a3fe45eb5a0b5ffbe8b1192783b1e03673', 'after': '7d66cdf8192cf16251bebc6334d67f20a202901b17a01b5f8b0e0b7508269184'}, 'logistics-backend/app/Services/Payments/ConsignmentShippingDeposit.php': {'before': None, 'after': '7ac4783e1bf75bbe1b2155f7c4280cfb7c2bca2f267099d2881b46e86d6589e6'}, 'logistics-backend/app/Services/Payments/CustomerFinanceService.php': {'before': '5e342024cb782ceb3b0e3725c3d95654110ee8f016d6a305841f9e830f39ba4e', 'after': '9ba78f7f7d0cbe131784cea917c3cb49aed7406e67fc970cbc5290d390859c27'}, 'logistics-backend/app/Services/Payments/CustomerNotificationService.php': {'before': '98cc4be08e622b8152610470d25beb55e0b570a5b92906831f5f87f114246346', 'after': 'd85035b94f8eed36a734dd6036850ea7af904ca698409852a2fece4aafaaff12'}, 'logistics-backend/app/Services/Payments/DepositPaymentAutomationService.php': {'before': 'd97bf1137d7253053f91056edc79bca61192059bbbe1ea4099a9ac1e2394526e', 'after': 'b36127d754e0c4a3b9b793820caeb51f446df46d05057eb62483a715934fd7b6'}, 'logistics-backend/app/Services/Payments/PaymentCollectionService.php': {'before': '4a383ba2fc807c1ec15ca834e046ea91d8d297fc0490026201eb179c8931199a', 'after': '1c56f2bbbe62a6ab616f6e0d34c503e174cc9677e4cba2cc7a00e0dcee2138de'}, 'logistics-backend/app/Services/Payments/PaymentVoucherService.php': {'before': 'f2b2d906b7f1f728748f58e3438c7aae5eb0f038f9ee32985b0b4cb033eb1e32', 'after': 'f4556ecf7e823f130d57eaafff4cf580759bb4c978d0f66d7d271e344251c279'}, 'logistics-backend/app/Services/Payments/SepayWebhookService.php': {'before': '5d93447d7f928a9aa90d394fae88873ccfaf4da2ffd78256db4275e917ac484c', 'after': 'eda60d84a757094d10884bdb1584684c347eab59b9c97801f3b1cab228e4877e'}, 'logistics-backend/app/Services/Payments/VipCodPolicy.php': {'before': '7ae33afb0e8c64d1f6dd1692ad05e48c197cf07585a582e666e6e5b1f63433a9', 'after': 'f3a92b4f72646e0abf0f7dab76f34358348bd0c590b0260eb912fe17e48b40d3'}, 'logistics-backend/app/Services/Reports/FinancialReportScope.php': {'before': '8cffb733907d1a2eb93c90e076a554e0c2d0afb854e1cf7aa58a4c18c8530818', 'after': '6617f0d98d90d4f0eaa614e98f012ea870e76998588d984a485cb0706fed2bac'}, 'logistics-backend/app/Services/Reports/FinancialReportService.php': {'before': 'f9072d4fd9e8a2fd1865450ff99e5a4c5cb1e5fc84c41a649a97624a603395e6', 'after': '16e0de24d8661c1d5220749c6052bd11f18f447a2253ae5408b7bd82479a4784'}, 'logistics-backend/config/consignment.php': {'before': None, 'after': '9fadd5578f7cc827bfa0a9fd3f30289ed5c6ffef61b764c7ec7f2091df9679dc'}, 'logistics-backend/database/migrations/2026_12_14_000092_create_consignment_and_value_added_services.php': {'before': None, 'after': '537086a0f71fb837d2e2b5fe263b77c5d2aa77898be7a9bd281c2379bb3b6f0c'}, 'logistics-backend/database/migrations/2026_12_14_000093_link_service_charges_and_shipping_deposits.php': {'before': None, 'after': '19bde674421fddbac27ebd779c5569e512a0e183995594cce0055f95eff9f86b'}, 'logistics-backend/database/migrations/2026_12_14_000094_preserve_cancelled_service_generations.php': {'before': None, 'after': '6906ea285dd6d216b38ea11bade363d6c314946a21e52347742ef045fa1a8131'}, 'logistics-backend/routes/api.php': {'before': '94546487e4a9ef8cf09e70f93140fff90395908bcc777449a57b275b5948d73f', 'after': '2f870daabe1e7b54ee90887bf7c6927789a2b2096ebfabbd602ac7f446bac217'}, 'logistics-backend/routes/console.php': {'before': '7785810a0a6bb86f42f521a061175309f99ef2fbe013b6f0386adc21671024ad', 'after': '362f550053cf4e4a3b15b26c2583d1561fc3b18fa339497ce225ab3b7b4e33d5'}, 'logistics-backend/routes/web.php': {'before': '88313a05cf3d4d08c320da41cb067167d4df22da757313871a64aa466fccdadc', 'after': '1d7a50384b38b037081eae62b539878f2df1c6851210fd90af2fb826d50261d5'}}
CONSIGNMENT_METHODS = [('Tests\\Feature\\ConsignmentBatchConcurrencyTest', 'test_two_staff_workers_cannot_split_the_same_consignment_group_across_batches'), ('Tests\\Feature\\ConsignmentVasFoundationTest', 'test_item_scoped_enrollment_and_mixed_package_require_current_customer_consent'), ('Tests\\Feature\\ConsignmentVasFoundationTest', 'test_paid_shipping_advance_is_replaced_only_after_approved_refund_reconciliation'), ('Tests\\Feature\\ConsignmentVasFoundationTest', 'test_customer_accepted_support_plan_splits_only_unreceived_items_and_replays_once'), ('Tests\\Feature\\ConsignmentVasFoundationTest', 'test_shipping_advance_above_final_freight_credits_only_the_unused_source_once'), ('Tests\\Feature\\ConsignmentVasFoundationTest', 'test_vietnam_settlement_applies_shipping_deposit_once_without_goods_or_purchase_fee')]
CONSIGNMENT_SUITE = '/(?:test_two_staff_workers_cannot_split_the_same_consignment_group_across_batches|test_item_scoped_enrollment_and_mixed_package_require_current_customer_consent|test_paid_shipping_advance_is_replaced_only_after_approved_refund_reconciliation|test_customer_accepted_support_plan_splits_only_unreceived_items_and_replays_once|test_shipping_advance_above_final_freight_credits_only_the_unused_source_once|test_vietnam_settlement_applies_shipping_deposit_once_without_goods_or_purchase_fee)$/'
CONSIGNMENT_MIGRATIONS = ['logistics-backend/database/migrations/2026_12_14_000092_create_consignment_and_value_added_services.php', 'logistics-backend/database/migrations/2026_12_14_000093_link_service_charges_and_shipping_deposits.php', 'logistics-backend/database/migrations/2026_12_14_000094_preserve_cancelled_service_generations.php']
CONSIGNMENT_REHEARSAL = '.codex-artifacts/consignment-main-backup-20261214-195454/evidence/migration-rehearsal.json'
CONSIGNMENT_REHEARSAL_SHA = '097b2cc867c7e4d211e2a69c4f8d3610e3ffecbda4a74a920582bf2e55be1793'
CONSIGNMENT_PREDECESSOR_PAIR = ('b31e4ee8de33b360c1ea69ada44adecbba062fe53bee8d5304adfcb22147bdbd', '1b556a93edf64dbd1c80ae9233b004d011990752be942467583d25278277b3f0')
CONSIGNMENT_RESTART_PRIOR = ('8915f5782ad3352a94117d55e92ecd4e83210405b7bbf796c9c75f3c955c8715', 'e31257e26b73d2f7cc371cf768e46f27d2506bbbc793ed62425b312bc9b7fb7c')
CONSIGNMENT_QA_FIXTURE = ('logistics-backend/database/seeders/ConsignmentVasQaSeeder.php', '809796261eb19e9cf385c752f8cac16802273104e051ca9e47ac27eb88b74dcd')


def trusted_receipt_origin(receipt,original,base_sha):
 current=receipt['baseline_sha256']==base_sha and receipt['runner_sha256']==original['groups']['backend'][RUNNER_PATH]
 legacy=receipt.get('module','finance')in ['finance','chatbot','security'] and LEGACY_REVIEW_BASELINES.get(receipt['baseline_sha256'])==receipt['runner_sha256']
 prior = (receipt['baseline_sha256'], receipt['runner_sha256']) == CONSIGNMENT_PREDECESSOR_PAIR and (
  receipt.get('module','finance') in {'finance','security','chatbot'}
  or (receipt.get('module'),receipt.get('scope')) == ('schema','notification-templates-091')
 )
 restart_prior = (receipt['baseline_sha256'], receipt['runner_sha256']) == CONSIGNMENT_RESTART_PRIOR and (
  receipt.get('module'), receipt.get('scope')
 ) == ('consignment', 'consignment-092-094')
 return current or legacy or prior or restart_prior

def schema_source(scope):
 spec=definition('schema',scope)
 if any(not(ROOT/p).is_file()or policy.sha(ROOT/p)!=spec['migration_sha256']for p in spec['paths']):raise RuntimeError('Exact migration091 bytes changed; owner review required')
 if not(ROOT/spec['test_path']).is_file()or policy.sha(ROOT/spec['test_path'])!=spec['test_sha256']:raise RuntimeError('Pinned schema test changed; owner review required')

def schema_evidence(file,scope):
 if not evidence_pass(file):return False
 cases=list(ET.parse(file).iter('testcase'));spec=definition('schema',scope)
 return len(cases)==len(spec['required_methods']) and not any(x.find('skipped')is not None for x in cases) and {x.get('name')for x in cases}==spec['required_methods'] and all(x.get('class')=='Tests\\Feature\\CustomerNotificationTemplateSchema091Test'for x in cases)

def schema_reports(directory,scope,started_ns=None,completed_ns=None):
 spec=definition('schema',scope);directory=Path(directory).resolve();records={};kinds=set()
 if not directory.is_relative_to(ROOT/'artifacts'):raise RuntimeError('Schema evidence directory outside artifacts')
 for file in sorted(directory.glob('q91_*.json')):
  row=policy.read(file)
  if row.get('database')!='logistics_system_test'or row.get('port')!=3311 or row.get('account')!='viettrung_qa_runner@127.0.0.1':raise RuntimeError('Schema physical QA identity invalid')
  if row.get('migration_sha256')!=spec['migration_sha256']or row.get('test_sha256')!=spec['test_sha256']:raise RuntimeError('Schema evidence source identity invalid')
  import re
  if not re.fullmatch(r'q91_[a-f0-9]{6}_',row.get('scratch_prefix','')):raise RuntimeError('Scratch prefix invalid')
  if started_ns is not None and not(started_ns<=row.get('generated_ns',0)<=completed_ns):raise RuntimeError('Schema evidence is not from this fresh run')
  if row['kind']=='legacy_preserved'and row['data']['before']!=row['data']['after']:raise RuntimeError('Legacy notification data changed')
  if row['kind']=='restore'and row['data'].get('round_trip_equal')is not True:raise RuntimeError('Schema restore not verified')
  kinds.add(row['kind']);records[str(file)]=policy.sha(file)
 if not {'ddl','foreign_key','restore','rollback_empty_or_disposable','legacy_preserved'}<=kinds:raise RuntimeError('Schema DDL/rollback/restore evidence incomplete')
 return records

def schema_receipt_evidence(receipt):
 schema_source(receipt['scope'])
 if receipt.get('format')!=2 or not schema_evidence(receipt['evidence'],receipt['scope']):raise RuntimeError('Schema JUnit incomplete or skipped')
 if set(receipt['changes'])!=definition('schema',receipt['scope'])['paths']:raise RuntimeError('Schema receipt accepts another path')
 for change in receipt['changes'].values():
  if change['before']is not None or change['after']!=definition('schema',receipt['scope'])['migration_sha256']:raise RuntimeError('Only addition of exact091 is accepted')
 records=schema_reports(Path(receipt['evidence']).parent,receipt['scope'],receipt['started_ns'],receipt['completed_ns'])
 if records!=receipt.get('schema_evidence'):raise RuntimeError('Schema evidence integrity changed')


def definition(module,scope=None):
 if module=='consignment':
  if scope!='consignment-092-094':raise RuntimeError('Exact consignment-092-094 scope required')
  return {'suite':CONSIGNMENT_SUITE}
 if module=='schema':
  if scope not in SCHEMA_SCOPES:raise RuntimeError('Choose the owner-reviewed migration091 scope explicitly')
  return SCHEMA_SCOPES[scope]
 if module=='security':
  if scope not in SECURITY_SCOPES:raise RuntimeError('Choose an approved security scope explicitly: '+', '.join(SECURITY_SCOPES))
  return SECURITY_SCOPES[scope]
 if scope is not None:raise RuntimeError('Only security/schema accepts --scope')
 if module=='chatbot':return {'suite':CHAT_SUITE}
 if module=='finance':return {'suite':SUITE}
 raise RuntimeError('Unknown review module')

def verify_runner(original):
 if policy.sha(__file__)!=original['groups']['backend'].get(RUNNER_PATH):
  raise RuntimeError('Verifier is not the pinned reviewed runner; separate runtime upgrade required')

def plan(rows,module,scope=None):
 definition(module,scope)
 if module=='consignment':
  if not rows:return []
  if {x['path'] for x in rows}!=set(CONSIGNMENT_PROTECTED) or len(rows)!=len(CONSIGNMENT_PROTECTED):
   raise RuntimeError('Unexpected protected additions, omissions or deletions')
  for x in rows:
   name=x['path']; before=CONSIGNMENT_PROTECTED[name]['before']
   if x['change']!=('modified' if before else 'added') or not (ROOT/name).is_file() or policy.sha(ROOT/name)!=CONSIGNMENT_PROTECTED[name]['after']:
    raise RuntimeError('Exact consignment hash mismatch: '+name)
  return rows
 selected=[x for x in rows if allowed(x['path'],module,scope)]
 if module=='schema':
  schema_source(scope)
  if any(x['category']=='schema'and x['path']not in definition(module,scope)['paths']for x in rows):raise RuntimeError('Unverified additional schema delta; fail closed')
  if any(x['path']not in definition(module,scope)['paths']for x in rows):raise RuntimeError('Unverified additional protected delta; fail closed')
  if any(x['change']!='added'for x in selected):raise RuntimeError('Only exact migration091 addition is accepted')
 blockers=[x for x in rows if x['category']in ['runtime','dependency','environment','security'] and not(module=='security'and allowed(x['path'],module,scope))]
 if blockers:raise RuntimeError('Unverified protected delta; no receipt: '+', '.join(x['path']for x in blockers))
 if module=='security'and any(x['change']=='deleted'for x in selected):raise RuntimeError('This security scope does not authorize source deletion')
 return selected

def digest(value):return hashlib.sha256(json.dumps(value,sort_keys=True,separators=(',',':')).encode()).hexdigest()

def security_evidence(file,scope):
 if not evidence_pass(file):return False
 cases=list(ET.parse(file).iter('testcase'))
 if any(x.find('skipped')is not None for x in cases):return False
 return SECURITY_SCOPES[scope]['required_classes']<={x.get('class')for x in cases}

def validate_snapshot(receipt):
 snapshot=receipt['source_fingerprint']
 if not snapshot or receipt['source_fingerprint_sha256']!=digest(snapshot):raise RuntimeError('Receipt source fingerprint invalid')
 if snapshot.get(RUNNER_PATH)!=receipt['runner_sha256']:raise RuntimeError('Receipt runner/source fingerprint mismatch')
 if receipt['qa_database']!='logistics_system_test:3311' or receipt['migration3310']is not False or receipt['optimized_promotion']is not False:raise RuntimeError('Receipt QA identity/scope invalid')
 if not isinstance(receipt['started_ns'],int)or not isinstance(receipt['completed_ns'],int)or receipt['completed_ns']<=receipt['started_ns']:raise RuntimeError('Receipt run identity invalid')
 for name,row in receipt['changes'].items():
  if row['after']!=snapshot.get(name):raise RuntimeError('Receipt scope/source fingerprint mismatch')

def publish_receipt(receipt,before,base_token):
 # A new receipt is never an import of an old JUnit or a caller-supplied test filter.
 if before!=fingerprint()or base_token!=policy.sha(policy.PRIVATE/'development-policy.json'):raise RuntimeError('Source or policy changed during QA; baseline unchanged')
 verify_runner(policy.read(policy.PRIVATE/'development-policy.json'))
 validate_snapshot(receipt)
 evidence=Path(receipt['evidence']).resolve()
 if not evidence.is_relative_to(ROOT/'artifacts/development-workflow')or policy.sha(evidence)!=receipt['evidence_sha256']or not evidence_pass(evidence):raise RuntimeError('QA evidence changed before receipt publication')
 if receipt.get('module')=='schema':schema_receipt_evidence(receipt)
 if receipt.get('module')=='consignment':consignment_receipt(receipt)
 if receipt['module']=='security'and not security_evidence(evidence,receipt['scope']):raise RuntimeError('Security evidence incomplete before publication')
 REVIEWS.mkdir(exist_ok=True)
 body=json.dumps(receipt,sort_keys=True,separators=(',',':'))
 file=REVIEWS/(str(receipt['completed_ns'])+'-'+hashlib.sha256(body.encode()).hexdigest()+'.json')
 temporary=file.with_suffix('.tmp')
 try:
  with temporary.open('x',encoding='utf-8')as stream:stream.write(body)
  os.replace(temporary,file)
 finally:temporary.unlink(missing_ok=True)
 return file
def describe(name):
 s=name.lower()
 if '/database/'in s:kind='schema'
 elif s.startswith('ops/')or '/app/console/'in s:kind='runtime'
 elif '/vendor/'in s or name.endswith(('composer.json','composer.lock','package.json','package-lock.json')):kind='dependency'
 elif '/.env'in s:kind='environment'
 elif '/config/'in s or '/routes/'in s:kind='configuration'
 elif any(x in s for x in ['middleware/','auth','security','redis','session','permission','/services/ai/']):kind='security'
 elif any(x in s for x in ['payment','finance','financial','fee','refund','voucher','pricing','wallet','ledger']):kind='finance'
 else:kind='protected source'
 if name in CHAT_PATHS:return {'category':'chatbot','module':'chatbot','action':'php artisan dev:review chatbot (QA3311, mocked provider)'}
 if any(name in spec['paths']for spec in SECURITY_SCOPES.values()):
  return {'category':'security','module':'security','action':'php artisan dev:review security --scope=purchase-intent (QA3311, mocked provider)'}
 action='php artisan dev:review finance (QA3311)'if kind=='finance'or name==MIGRATION else'review exact delta and its verifier; see docs/development-runtime/WORKFLOW.md'
 return {'category':kind,'module':'payments/fees'if kind=='finance'or name==MIGRATION else kind,'action':action}
def allowed(name,module='finance',scope=None):
 if module=='consignment':return scope=='consignment-092-094' and name in CONSIGNMENT_PROTECTED
 if module=='schema':return scope in SCHEMA_SCOPES and name in SCHEMA_SCOPES[scope]['paths']
 if module=='security':return scope in SECURITY_SCOPES and name in SECURITY_SCOPES[scope]['paths']
 if module=='chatbot':return name in CHAT_PATHS
 if module!='finance':return False
 return describe(name)['category']=='finance'or name==MIGRATION
def qa_environment(values):
 system={'PATH','SYSTEMROOT','WINDIR','COMSPEC','TEMP','TMP','LOCALAPPDATA','APPDATA','USERPROFILE','HOMEDRIVE','HOMEPATH','PATHEXT','PROGRAMFILES','PROGRAMFILES(X86)','PROGRAMW6432','PROCESSOR_ARCHITECTURE','NUMBER_OF_PROCESSORS'}
 env={k:v for k,v in os.environ.items()if k.upper()in system}
 env.update({k:str(v)for k,v in values.items()})
 xml=ET.parse(ROOT/'logistics-backend/phpunit.xml');env.update({x.get('name'):x.get('value')for x in xml.findall('./php/env')})
 env.update(APP_ENV='testing',DB_URL='',DATABASE_URL='')
 return env
def fingerprint():
 b=ROOT/'logistics-backend';out={}
 # Include knowledge, dependencies, environment/config and the review machinery,
 # not only PHP: a concurrent knowledge edit must invalidate the test run too.
 for f in policy.paths_for('backend'):
  if f.is_file():out[f.relative_to(ROOT).as_posix()]=policy.sha(f)
 for folder in ['app','graphql','routes','config','database','tests']:
  for f in(b/folder).rglob('*'):
   if f.is_file()and f.suffix in ['.php','.graphql']:out[f.relative_to(ROOT).as_posix()]=policy.sha(f)
 return out
def evidence_pass(file):
 tree=ET.parse(file);cases=list(tree.iter('testcase'))
 return any(x.find('skipped')is None for x in cases)and not list(tree.iter('failure'))and not list(tree.iter('error'))and all(int(x.get('failures','0'))==0 and int(x.get('errors','0'))==0 for x in tree.iter()if x.tag in ['testsuite','testsuites'])
CONSIGNMENT_MAIN_PILOT_SOURCE = {'logistics-backend/app/Models/FeeRateCard.php': {'before': '508b92879c79a1b248222570533855916fad8967fcb235da0d133372625bb2e0', 'after': 'acd5dee5463cdba7c0a0b0424e22d48e80d88af16ac811dedb17a9d9eeffe46a', 'protected': True}, 'logistics-backend/app/Services/Fees/ValueAddedService.php': {'before': '9c29ec929df3f6d8123079d605c1fc75b665bc467145c4c0c4f07a3f7cc79692', 'after': 'e793bf9343762f083c3fa8401701021294d03daec387c0f5de882d6b9b8b9c21', 'protected': True}, 'logistics-backend/app/Services/Payments/ConsignmentShippingDeposit.php': {'before': '7ac4783e1bf75bbe1b2155f7c4280cfb7c2bca2f267099d2881b46e86d6589e6', 'after': '7f8d9d9e560f76cf094d3d0c03f8b69c9ee82ef43c0a89c368f7b6b9f11b2998', 'protected': True}, 'logistics-backend/config/consignment.php': {'before': '9fadd5578f7cc827bfa0a9fd3f30289ed5c6ffef61b764c7ec7f2091df9679dc', 'after': '324df07a4e275ff678d2a7837a11ad8b81e1733c0dcb77bacdb49ca64645cd1d', 'protected': True}}


def effective(original,base_sha):
 data=copy.deepcopy(original)
 if not REVIEWS.exists():return data
 for file in sorted(REVIEWS.glob('*.json')):
  receipt=policy.read(file)
  if receipt['baseline_sha256']!=base_sha and receipt['baseline_sha256']not in LEGACY_REVIEW_BASELINES and receipt['baseline_sha256'] not in {CONSIGNMENT_PREDECESSOR_PAIR[0],CONSIGNMENT_RESTART_PRIOR[0]}:continue
  if not trusted_receipt_origin(receipt,original,base_sha):raise RuntimeError('Untrusted review baseline/runner origin')
  body=json.dumps(receipt,sort_keys=True,separators=(',',':')).encode()
  if not file.stem.endswith(hashlib.sha256(body).hexdigest()):raise RuntimeError('Development review receipt identity changed: '+file.name)
  evidence=Path(receipt['evidence']).resolve()
  if not evidence.is_relative_to(ROOT/'artifacts/development-workflow')or policy.sha(evidence)!=receipt['evidence_sha256']or not evidence_pass(evidence):raise RuntimeError('Development scoped QA evidence invalid')
  module=receipt.get('module','finance');scope=receipt.get('scope');spec=definition(module,scope)
  if receipt['suite']!=spec['suite'] or not trusted_receipt_origin(receipt,original,base_sha):raise RuntimeError('Development QA verifier changed; review runtime verifier')
  if module=='security'and receipt.get('format')!=2:raise RuntimeError('Security receipt requires source-bound format 2')
  if receipt.get('format')==2:
   validate_snapshot(receipt)
   if module=='security'and not security_evidence(evidence,scope):raise RuntimeError('Security QA evidence is incomplete')
  elif receipt.get('format',1)!=1:raise RuntimeError('Unknown receipt format')
  if module=='schema':schema_receipt_evidence(receipt)
  if module=='consignment':consignment_receipt(receipt)
  for name,row in receipt['changes'].items():
   if not allowed(name,module,scope)or data['groups']['backend'].get(name)!=row['before']:raise RuntimeError('Development receipt scope/order mismatch: '+name)
   if module=='security'and row['after']is None:raise RuntimeError('Security deletion is not approved')
   if row['after']is None:data['groups']['backend'].pop(name,None)
   else:data['groups']['backend'][name]=row['after']
  data.setdefault('pending_schema',[]).extend(receipt.get('pending_schema',[]))
 for name, delta in CONSIGNMENT_MAIN_PILOT_SOURCE.items():
  if data['groups']['backend'].get(name) != delta['before']:
   raise RuntimeError('Consignment pilot predecessor differs: '+name)
  data['groups']['backend'][name] = delta['after']
 return data
def consignment_source(root):
    for name, expected in CONSIGNMENT_APPLICATION.items():
        file = root / name
        if not file.is_file() or policy.sha(file) != expected:
            raise RuntimeError('Consignment application source differs: ' + name)


def consignment_evidence(file):
    if not evidence_pass(file):
        return False
    cases = list(ET.parse(file).iter('testcase'))
    return (
        len(cases) == len(CONSIGNMENT_METHODS)
        and {(x.get('class'), x.get('name')) for x in cases} == set(CONSIGNMENT_METHODS)
        and not any(x.find('skipped') is not None for x in cases)
    )


def consignment_receipt(receipt):
    if (
        receipt.get('format') != 2
        or set(receipt['changes']) != set(CONSIGNMENT_PROTECTED)
        or receipt.get('pending_schema') != CONSIGNMENT_MIGRATIONS
        or not consignment_evidence(receipt['evidence'])
        or receipt.get('qa_source_fingerprint_sha256') != digest(CONSIGNMENT_APPLICATION)
        or receipt.get('schema_rehearsal_sha256') != CONSIGNMENT_REHEARSAL_SHA
    ):
        raise RuntimeError('Consignment receipt scope or evidence incomplete')
    for name, change in receipt['changes'].items():
        if change != CONSIGNMENT_PROTECTED[name]:
            raise RuntimeError('Consignment receipt hash mismatch: ' + name)


def consignment_qa_snapshot(qa):
    backend = qa / 'logistics-backend'
    paths = [backend / name for name in ['.env.testing', 'phpunit.xml', 'composer.lock', 'vendor/autoload.php', 'vendor/composer/installed.php']]
    paths += [file for folder in ['app', 'database', 'config', 'routes', 'graphql', 'tests', 'bootstrap']
              for file in (backend / folder).rglob('*') if file.is_file()
              and file.suffix in {'.php', '.graphql'} and 'cache' not in file.relative_to(backend).parts[:-1]]
    return {file.relative_to(qa).as_posix(): policy.sha(file) for file in sorted(set(paths))}


def assert_consignment_qa_server(php, env):
    if (env.get('DB_HOST'), env.get('DB_PORT'), env.get('DB_DATABASE'), env.get('DB_USERNAME')) != (
        '127.0.0.1', '3311', 'logistics_system_test', 'viettrung_qa_runner'
    ):
        raise RuntimeError('Unexpected QA identity')
    probe = """
try {
    $db = new PDO('mysql:host=127.0.0.1;port=3311;dbname=logistics_system_test',
        'viettrung_qa_runner', getenv('DB_PASSWORD'), [PDO::ATTR_TIMEOUT => 3]);
    $row = $db->query('SELECT @@server_uuid, @@port, DATABASE(), CURRENT_USER()')->fetch(PDO::FETCH_NUM);
    if (($row[0] ?? null) !== 'dc11088a-e0b4-11f1-8f5d-b44506abce66' || (int) ($row[1] ?? 0) !== 3311
        || ($row[2] ?? null) !== 'logistics_system_test' || ($row[3] ?? null) !== 'viettrung_qa_runner@127.0.0.1') exit(3);
    $names = $db->query("SELECT migration FROM migrations WHERE migration REGEXP '^2026_12_14_00009[2-4]_' ORDER BY migration")->fetchAll(PDO::FETCH_COLUMN);
    echo json_encode($names, JSON_THROW_ON_ERROR);
} catch (Throwable $error) { exit(4); }
"""
    result = subprocess.run([php,'-r',probe],env=env,capture_output=True,text=True,timeout=10)
    if result.returncode or json.loads(result.stdout) != [Path(name).stem for name in CONSIGNMENT_MIGRATIONS]:
        raise RuntimeError('Physical QA UUID, account or exact migration 092–094 records differ')


def review_consignment(scope):
    spec = definition('consignment', scope)
    verify_runner(policy.read(policy.PRIVATE/'development-policy.json'))
    from command_lock import command_lock
    with command_lock(policy.PRIVATE/'development-finance-review.lock', action='Exact consignment QA verification', timeout=15):
        rows = plan(policy.changes('backend'), 'consignment', scope)
        if not rows:
            print('No scoped delta; no tests or baseline update needed')
            return 0
        original = policy.read(policy.PRIVATE/'development-policy.json')
        base_sha = policy.sha(policy.PRIVATE/'development-policy.json')
        current = effective(original, base_sha)['groups']['backend']
        if any(current.get(name) != item['before'] for name, item in CONSIGNMENT_PROTECTED.items()):
            raise RuntimeError('Consignment scope predecessor changed')
        for label in ['main-local-state', 'main-local-fallback-state']:
            if list((policy.PRIVATE/label/'active').glob('*.json')):
                raise RuntimeError('Wait for Main requests to drain before review')
        consignment_source(ROOT)
        qa = ROOT/'.codex-artifacts/consignment-qa-20261214'
        consignment_source(qa)
        if policy.sha(qa/CONSIGNMENT_QA_FIXTURE[0]) != CONSIGNMENT_QA_FIXTURE[1]:
            raise RuntimeError('Reviewed QA fixture differs')
        qa_backend = qa/'logistics-backend'
        rehearsal = ROOT/CONSIGNMENT_REHEARSAL
        if policy.sha(rehearsal) != CONSIGNMENT_REHEARSAL_SHA:
            raise RuntimeError('Isolated migration rehearsal changed')
        p = policy.profile()
        qa_identity = ROOT/'.codex-artifacts/original-source-integration-20261211/private/qa-profile.json'
        policy.syntax(p, [ROOT/name for name in CONSIGNMENT_APPLICATION if name.endswith(('.php','.graphql'))])
        verified = subprocess.run([p['php'], str(ROOT/'ops/dev_review_identity.php'), str(qa_identity), '--environment'],
                                  check=True, capture_output=True, text=True, timeout=10)
        env = qa_environment(json.loads(verified.stdout))
        assert_consignment_qa_server(p['php'],env)
        started = time.time_ns()
        snapshot = fingerprint()
        qa_snapshot = consignment_qa_snapshot(qa)
        job = ROOT/'artifacts/development-workflow'/('qa-consignment-'+str(started))
        job.mkdir(parents=True)
        evidence = job/'qa.xml'
        with (job/'tests.log').open('wb') as log:
            result = subprocess.run([p['php'], 'vendor/bin/phpunit', '--do-not-cache-result', '--filter', spec['suite'],
                                     '--log-junit', str(evidence)], cwd=qa_backend, env=env, stdout=log, stderr=log,
                                    timeout=180, creationflags=0x08000000)
        if result.returncode or not consignment_evidence(evidence):
            raise RuntimeError('Exact consignment QA failed; inspect '+str(job/'tests.log'))
        consignment_source(ROOT)
        consignment_source(qa)
        if qa_snapshot != consignment_qa_snapshot(qa):
            raise RuntimeError('QA source changed during verification')
        receipt = {
            'baseline_sha256': base_sha, 'suite': spec['suite'], 'module': 'consignment', 'scope': scope,
            'runner_sha256': policy.sha(__file__), 'evidence': str(evidence), 'evidence_sha256': policy.sha(evidence),
            'changes': CONSIGNMENT_PROTECTED, 'pending_schema': CONSIGNMENT_MIGRATIONS, 'qa_database': 'logistics_system_test:3311',
            'migration3310': False, 'optimized_promotion': False, 'format': 2,
            'source_fingerprint': snapshot, 'source_fingerprint_sha256': digest(snapshot),
            'qa_source_fingerprint_sha256': digest(CONSIGNMENT_APPLICATION),
            'schema_rehearsal_sha256': CONSIGNMENT_REHEARSAL_SHA,
            'started_ns': started, 'completed_ns': time.time_ns(),
        }
        publish_receipt(receipt, snapshot, base_sha)
        print('Exact consignment QA PASS; Development source only. Schema activation and flags are separate.\n'+str(evidence))
    return 0


def main():
 import argparse
 q=argparse.ArgumentParser();q.add_argument('action',choices=['check','review']);q.add_argument('module',nargs='?',choices=['finance','chatbot','security','schema','consignment']);q.add_argument('--scope');q.add_argument('--json',action='store_true');a=q.parse_args()
 if a.action=='review' and a.module=='consignment':return review_consignment(a.scope)
 rows=policy.changes('backend');data=policy.load()
 if a.action=='check':
  syntax_error=None
  try:policy.syntax(policy.profile())
  except RuntimeError as e:syntax_error=str(e)
  if a.json:print(json.dumps({'blocked':rows,'syntax_error':syntax_error,'pending_schema':data.get('pending_schema',[])},indent=2))
  else:
   for x in rows:print(f"{x['change']}: {x['path']} [{x['category']}]\n  {x['action']}")
   for name in data.get('pending_schema',[]):print('Pending migration definition ONLY (not executed): '+name+'; manual receipts remain503 until separately approved migration3310')
   if syntax_error:print(syntax_error)
   if not rows and not syntax_error:print('Development protected baseline OK. Ordinary PHP/GraphQL syntax OK; Optimized unchanged.')
  return 2 if rows or syntax_error else 0
 spec=definition(a.module,a.scope);suite=spec['suite']
 verify_runner(policy.read(policy.PRIVATE/'development-policy.json'))
 selected=plan(rows,a.module,a.scope)
 if not selected:print('No scoped delta; no tests or baseline update needed');return 0
 from command_lock import command_lock
 # QA/baseline serialization must not hold the backend mode-switch lease;
 # independent Vite terminals remain usable while this verifier runs.
 with command_lock(policy.PRIVATE/'development-finance-review.lock',action='Scoped Development scoped QA',timeout=15):
  # Re-read after acquiring the existing review lease: another review may have
  # completed while waiting. Do not certify stale before-hashes.
  rows=policy.changes('backend');selected=plan(rows,a.module,a.scope)
  if not selected:print('No scoped delta; no tests or baseline update needed');return 0
  base_token=policy.sha(policy.PRIVATE/'development-policy.json')
  for label in ['main-local-state','main-local-fallback-state']:
   v=policy.PRIVATE/label
   if list((v/'active').glob('*.json')):raise RuntimeError('Wait for active main requests to drain before review')
  # Identity helper performs SELECT only, using the existing isolated config.
  p=policy.profile();qa=ROOT/'.codex-artifacts/original-source-integration-20261211/private/qa-profile.json'
  policy.syntax(p,[ROOT/x['path']for x in selected])
  verified=subprocess.run([p['php'],str(ROOT/'ops/dev_review_identity.php'),str(qa),'--environment'],check=True,capture_output=True,text=True,timeout=10)
  # Artisan has loaded main .env into its child environment. Never let those
  # settings override PHPUnit's QA values (including nested worker processes).
  env=qa_environment(json.loads(verified.stdout))
  if env.get('DB_PORT')!='3311'or env.get('DB_DATABASE')!='logistics_system_test'or env.get('DB_USERNAME')!='viettrung_qa_runner'or env.get('DB_HOST')!='127.0.0.1':raise RuntimeError('QA environment identity invalid')
  started=time.time_ns();snapshot=fingerprint();job=ROOT/'artifacts/development-workflow'/('qa-'+a.module+'-'+str(started));job.mkdir(parents=True);evidence=job/'qa.xml'
  if a.module=='schema':
   schema_source(a.scope);env['SCHEMA091_EVIDENCE_DIR']=str(job)
  with(job/'tests.log').open('wb')as log:
   result=subprocess.run([p['php'],'vendor/phpunit/phpunit/phpunit','--filter',suite,'--log-junit',str(evidence)],cwd=ROOT/'logistics-backend',env=env,stdout=log,stderr=log,timeout=240,creationflags=0x08000000)
  if result.returncode or not evidence_pass(evidence):raise RuntimeError('QA failed; baseline unchanged. Inspect '+str(job/'tests.log'))
  if a.module=='security'and not security_evidence(evidence,a.scope):raise RuntimeError('Security QA required classes missing or skipped; baseline unchanged')
  if a.module=='schema'and not schema_evidence(evidence,a.scope):raise RuntimeError('Schema required methods missing/skipped; no receipt')
  subprocess.run([p['php'],str(ROOT/'ops/dev_missing_schema.php')],check=True,capture_output=True,text=True,timeout=10)
  if snapshot!=fingerprint()or base_token!=policy.sha(policy.PRIVATE/'development-policy.json'):raise RuntimeError('Source or policy changed during QA; baseline unchanged; rerun only after source is stable')
  original=policy.read(policy.PRIVATE/'development-policy.json');base_sha=policy.sha(policy.PRIVATE/'development-policy.json');current=policy.load()['groups']['backend']
  changes={x['path']:{'before':current.get(x['path']),'after':policy.sha(ROOT/x['path'])if(ROOT/x['path']).is_file()else None}for x in selected}
  receipt={'baseline_sha256':base_sha,'suite':suite,'module':a.module,'runner_sha256':policy.sha(__file__),'evidence':str(evidence),'evidence_sha256':policy.sha(evidence),'changes':changes,'pending_schema':[MIGRATION]if MIGRATION in changes else[],'qa_database':'logistics_system_test:3311','migration3310':False,'optimized_promotion':False}
  receipt.update(format=2,scope=a.scope,source_fingerprint=snapshot,source_fingerprint_sha256=digest(snapshot),started_ns=started,completed_ns=time.time_ns())
  if a.module=='schema':
   schema_source(a.scope);receipt['schema_evidence']=schema_reports(job,a.scope,started,receipt['completed_ns']);receipt['pending_schema']=sorted(spec['paths'])
  publish_receipt(receipt,snapshot,base_token)
  print('Scoped QA PASS; accepted '+str(len(changes))+' exact Development paths. Optimized manifest/approval/receipt unchanged. Migration definitions only; no migration executed.\n'+str(evidence))
 return 0
if __name__=='__main__':
 try:sys.exit(main())
 except Exception as e:print('Development review refused: '+str(e),file=sys.stderr);sys.exit(1)
