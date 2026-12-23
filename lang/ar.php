<?php

$base = require __DIR__ . '/en.php';

return array_replace_recursive($base, [
    'bottext' => [
        'open_button' => '📝 تعديل نصوص البوت',
        'btn_close' => '❌ إغلاق',
        'msg_saved' => '✅ تم حفظ النص بنجاح.',
        'langs' => [
            'fa' => '🇮🇷 فارسی',
            'en' => '🇬🇧 English',
            'ru' => '🇷🇺 Русский',
            'zh' => '🇨🇳 中文',
            'ar' => '🇸🇦 العربية',
        ],
    ],
    'language' => [
        'selectPrompt' => '🌏 يرجى اختيار اللغة المفضلة:',
        'changeButton' => '🌏 تغيير اللغة',
        'setSuccess' => '✅ تم تغيير اللغة بنجاح',
        'btnFa' => '🇮🇷 فارسی',
        'btnEn' => '🇬🇧 English',
        'btnRu' => '🇷🇺 Русский',
        'btnZh' => '🇨🇳 中文',
        'btnAr' => '🇸🇦 العربية',
    ],
    'textbot' => [
        'sell' => '🔐 شراء اشتراك VPN',
        'purchasedServices' => '📦 خدماتي المشتراة',
        'extend' => '♻️ تجديد الاشتراك',
        'userTest' => '🧪 حساب تجريبي',
        'accountWallet' => '👤 الحساب / المزيد',
        'addBalance' => '💳 شحن الرصيد',
        'tariffList' => '📋 قائمة الأسعار',
        'support' => '💬 الدعم الفني',
        'help' => '📚 الشروحات',
        'affiliates' => '🤝 الدعوة والربح',
        'discount' => '🎁 كود الخصم / الهدية',
        'wheelLuck' => '🎡 عجلة الحظ',
        'agentPanel' => '🧑‍💼 لوحة الوكيل',
        'requestAgent' => '📝 طلب وكالة',
        'faq' => '❓ الأسئلة الشائعة',
        'tetrapay' => '💳 بوابة تترابي (TetraPay)',
    ],
    'users' => [
        'text_start' => '👋 أهلاً بك! اختر الخدمة المطلوبة من القائمة أدناه:',
        'backbtn' => '🔙 رجوع',
        'invalidCommand' => '❌ الأمر غير معروف. يرجى استخدام أزرار القائمة.',
        'Balance' => [
            'payments' => '💳 الانتقال للدفع',
            'linkpayments' => '⏳ جاري إنشاء رابط الدفع...',
            'errorLinkPayment' => '❌ تعذر إنشاء رابط الدفع حالياً. حاول مرة أخرى لاحقاً.',
            'invoiceCreated2' => "🧾 تم إنشاء فاتورتك بنجاح\n\nرقم الطلب: <code>%s</code>\nالمبلغ: <b>%s</b> تومان\n\nاضغط على الزر أدناه لإتمام الدفع:",
        ],
    ],
    'paymentGateway' => [
        'statusSuccess' => 'تم الدفع بنجاح',
        'statusFailed' => 'فشل الدفع',
        'giftReport' => '🎁 تم إضافة <b>%s</b> تومان كاسترداد نقدي إلى محفظتك!',
    ],
    'Admin' => [
        'panelAdmin' => '⚙️ لوحة الإدارة',
        'backAdminBtn' => '🔙 رجوع للوحة الإدارة',
        'backMenuBtn' => '🔙 القائمة الرئيسية',
    ],
]);
