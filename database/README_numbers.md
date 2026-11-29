# أرقام الزجاجات والأنواع — الشكل الحالي

## ١) الأجهزة (أسماء بس)
- الكتالوج بييجي مع النسخة في `database/names/device_names.tsv` — **٦٣٢٣ اسم** مقسّمين على
  ١٨ ماركة (Samsung، Apple، Xiaomi، Vivo، Oppo، Realme، Infinix، Tecno، Honor، Huawei،
  Nokia، OnePlus، Motorola، Google، Lava، Lenovo، TCL، Itel).
- بيتزرع مرة واحدة على أي متجر (جديد أو قديم) من `Database::ensureDeviceNames()`.
- الأدمن بيضيف من الشاشة: ماركة جديدة + اسم جهاز جديد، وكل اسم جديد **بياخد رقم لوحده على طول**.
- الأسماء مش متكررة (UNIQUE على brand + model_name) ومفيش أسماء موردين زي «ZEUS».

## ٢) الأنواع
الملف `database/asly_store_data.sql` بيجي بـ ٣ أنواع وسعرها بس (HD، باندا، برايفسي) —
**مفيش أرقام زجاجات ولا اسكرينات جاهزة**، عشان الأدمن يبدأ من عنده. بيتبني بـ
`python3 tools/build_catalog.py`.

## ٣)Numbers (رقم الزجاجة)
- كل اسم جهاز بيتربط برقم في `device_glass_map`، والرقم ليه رف في `screen_glasses.shelf_code`.
- العدد بيتسجل على الاسكرينة (`screen_protectors.quantity`) وبالتالي على الرقم من خلال
  `screen_glass_links`.
- لوحة «الرف والعدد» بتعرض كل رقم في سطر: الرف | الرقم | الاسم | عدد كل نوع | الإجمالي | حفظ.
