<?php

/**
 * Workbook import configuration.
 *
 * The real client workbook is not available yet, so labels and sheet names are
 * configurable and no fixed cell coordinates are committed. The parser scans
 * for the header row instead of assuming row 1. Update this file after the
 * workbook is inspected; do not hard-code coordinates in parser code.
 */
return [
    'storage_disk' => 'imports',
    'preview_ttl_minutes' => (int) env('IMPORT_PREVIEW_TTL_MINUTES', 60),

    'max_file_size' => (int) env('IMPORT_MAX_FILE_SIZE', 10 * 1024 * 1024),
    'max_rows' => (int) env('IMPORT_MAX_ROWS', 20000),
    'max_columns' => (int) env('IMPORT_MAX_COLUMNS', 200),
    'max_cells' => (int) env('IMPORT_MAX_CELLS', 500000),
    'header_scan_rows' => (int) env('IMPORT_HEADER_SCAN_ROWS', 30),

    'allowed_extensions' => ['xlsx', 'xlsm'],

    'allowed_mime_types' => [
        'application/zip',
        'application/octet-stream',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.ms-excel.sheet.macroEnabled.12',
    ],

    'sheets' => [
        'registration' => [
            'name' => 'التسجيل_المبدأي',
            'shape' => 'single',
            'header_row' => null,
            'min_header_matches' => 2,
            'required' => ['age', 'nationality', 'neighborhood', 'initial_problem'],
            'field_map' => [
                'اسم الطفل' => 'child_name',
                'اسم الطالب' => 'child_name',
                'اسم الحالة' => 'child_name',
                'الاسم' => 'child_name',
                'اسم ولي الأمر' => 'parent_name',
                'اسم ولي الامر' => 'parent_name',
                'اسم الأب' => 'parent_name',
                'اسم الأم' => 'mother_name',
                'العمر' => 'age',
                'عمر الطفل' => 'age',
                'تاريخ الميلاد' => 'date_of_birth',
                'الجنسية' => 'nationality',
                'الحي' => 'neighborhood',
                'الحي السكني' => 'neighborhood',
                'المدينة' => 'city',
                'المشكلة المبدئية' => 'initial_problem',
                'المشكلة المبدئيه' => 'initial_problem',
                'المشكلة' => 'initial_problem',
                'سبب الزيارة' => 'initial_problem',
                'الشكوى' => 'initial_problem',
                'مصدر المعرفة' => 'knowledge_source',
                'كيف عرفت عن المركز' => 'knowledge_source',
                'رقم الهوية' => 'identity_number',
                'رقم الهوية الوطنية' => 'identity_number',
                'الهوية' => 'identity_number',
                'رقم الجوال' => 'phone',
                'الجوال' => 'phone',
                'الهاتف' => 'phone',
                'جوال الأم' => 'mother_phone',
                'رقم جوال الأم' => 'mother_phone',
                'تم التحقق من الهوية' => 'identity_verified',
                'الفرع' => 'branch',
                'تاريخ التسجيل' => 'registration_date',
                'ملاحظات' => 'notes',
            ],
        ],

        'appointments' => [
            'name' => 'حجز_ومتابعة_المواعيد',
            'shape' => 'table',
            'header_row' => null,
            'min_header_matches' => 2,
            'required' => ['appointment_date'],
            'field_map' => [
                'اسم الطفل' => 'child_reference',
                'كود الطفل' => 'child_reference',
                'الاسم' => 'child_reference',
                'رقم الجوال' => 'phone',
                'الجوال' => 'phone',
                'الهاتف' => 'phone',
                'تاريخ الموعد' => 'appointment_date',
                'التاريخ' => 'appointment_date',
                'وقت الموعد' => 'appointment_time',
                'الوقت' => 'appointment_time',
                'الساعة' => 'appointment_time',
                'الفرع' => 'branch',
                'القسم' => 'department',
                'التخصص' => 'department',
                'الأخصائي' => 'specialist',
                'الاخصائي' => 'specialist',
                'المعالج' => 'specialist',
                'نوع الموعد' => 'appointment_type',
                'نوع الجلسة' => 'appointment_type',
                'الحالة' => 'status',
                'حالة الموعد' => 'status',
                'الأولوية' => 'priority',
                'الاولوية' => 'priority',
                'ملاحظات' => 'notes',
                'الملاحظات' => 'notes',
            ],
        ],

        'receipt' => [
            'name' => 'إيصال_الموعد',
            'shape' => 'receipt',
            'header_row' => null,
            'importable' => false,
            'field_map' => [],
        ],
    ],
];
