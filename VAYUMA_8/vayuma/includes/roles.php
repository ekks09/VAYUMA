<?php
/**
 * VAYUMA — Canonical 19-role value-chain registry (EN / natural Kenyan SW).
 *
 * Single source for role labels, licensed/accredited flags and the
 * role-appropriate inquiry call-to-action used by the community feed,
 * member directory and profile badges. Keys match users.role and
 * includes/role_routes.php exactly.
 */
if (!function_exists('vayuma_roles')) {
    function vayuma_roles(): array
    {
        static $roles = null;
        if ($roles !== null) return $roles;
        $roles = [
            'farmer' => ['en' => 'Farmer', 'sw' => 'Mkulima', 'licensed' => false, 'cta_en' => 'Message farmer', 'cta_sw' => 'Tuma ujumbe kwa mkulima'],
            'consumer' => ['en' => 'Consumer', 'sw' => 'Mlaji', 'licensed' => false, 'cta_en' => 'Message consumer', 'cta_sw' => 'Tuma ujumbe kwa mlaji'],
            'buyer' => ['en' => 'Buyer', 'sw' => 'Mnunuzi', 'licensed' => false, 'cta_en' => 'Inquire on demand', 'cta_sw' => 'Uliza kuhusu mahitaji ya soko'],
            'transport_provider' => ['en' => 'Transport Provider', 'sw' => 'Mtoa Usafiri', 'licensed' => false, 'cta_en' => 'Request delivery quote', 'cta_sw' => 'Omba bei ya usafiri'],
            'input_supplier' => ['en' => 'Input Supplier', 'sw' => 'Msambazaji wa Pembejeo', 'licensed' => false, 'cta_en' => 'Request a quote', 'cta_sw' => 'Omba bei ya pembejeo'],
            'manufacturer' => ['en' => 'Manufacturer', 'sw' => 'Mtengenezaji', 'licensed' => false, 'cta_en' => 'Inquire on supply', 'cta_sw' => 'Uliza kuhusu usambazaji'],
            'warehouse_provider' => ['en' => 'Warehouse Provider', 'sw' => 'Mtoa Hifadhi / Ghala', 'licensed' => false, 'cta_en' => 'Ask about storage', 'cta_sw' => 'Uliza kuhusu uhifadhi'],
            'retailer' => ['en' => 'Retailer', 'sw' => 'Muuzaji wa Rejareja', 'licensed' => false, 'cta_en' => 'Inquire on stock', 'cta_sw' => 'Uliza kuhusu bidhaa'],
            'agribusiness' => ['en' => 'Agribusiness / Trader', 'sw' => 'Mfanyabiashara wa Kilimo', 'licensed' => false, 'cta_en' => 'Inquire on demand', 'cta_sw' => 'Uliza kuhusu mahitaji ya soko'],
            'cooperative' => ['en' => 'Cooperative', 'sw' => 'Ushirika', 'licensed' => true, 'cta_en' => 'Explore group programmes', 'cta_sw' => 'Chunguza mipango ya ushirika'],
            'researcher' => ['en' => 'Researcher', 'sw' => 'Mtafiti', 'licensed' => false, 'cta_en' => 'Ask a research question', 'cta_sw' => 'Uliza swali la utafiti'],
            'extension_officer' => ['en' => 'Agricultural Extension Officer', 'sw' => 'Afisa Ugani wa Kilimo', 'licensed' => true, 'cta_en' => 'Ask extension officer', 'cta_sw' => 'Uliza afisa ugani'],
            'veterinary_officer' => ['en' => 'Veterinary Officer', 'sw' => 'Afisa wa Mifugo', 'licensed' => true, 'cta_en' => 'Ask the veterinary officer', 'cta_sw' => 'Uliza daktari wa mifugo'],
            'financial_institution' => ['en' => 'Financial Institution', 'sw' => 'Taasisi ya Kifedha', 'licensed' => true, 'cta_en' => 'Ask about financing', 'cta_sw' => 'Uliza kuhusu ufadhili'],
            'insurance_provider' => ['en' => 'Insurance Provider', 'sw' => 'Mtoa Bima', 'licensed' => true, 'cta_en' => 'Ask about cover', 'cta_sw' => 'Uliza kuhusu bima'],
            'government_officer' => ['en' => 'Government Officer', 'sw' => 'Afisa wa Serikali', 'licensed' => true, 'cta_en' => 'Ask about programmes', 'cta_sw' => 'Uliza kuhusu mipango ya serikali'],
            'ngo_partner' => ['en' => 'NGO / Development Partner', 'sw' => 'Shirika la Maendeleo / NGO', 'licensed' => false, 'cta_en' => 'Explore programmes', 'cta_sw' => 'Chunguza mipango ya maendeleo'],
            'agricultural_service_provider' => ['en' => 'Agricultural Service Provider', 'sw' => 'Mtoa Huduma za Kilimo', 'licensed' => false, 'cta_en' => 'Request a service', 'cta_sw' => 'Omba huduma ya kilimo'],
            'strategic_partner' => ['en' => 'Strategic Partner', 'sw' => 'Mshirika Mkuu', 'licensed' => false, 'cta_en' => 'Discuss partnership', 'cta_sw' => 'Jadili ushirikiano'],
        ];
        return $roles;
    }
}
if (!function_exists('vayuma_role_label')) {
    function vayuma_role_label(?string $role, ?string $lang = null): string
    {
        $key = strtolower(trim((string)$role));
        $roles = vayuma_roles();
        if (!isset($roles[$key])) return $key !== '' ? ucfirst(str_replace('_', ' ', $key)) : '';
        return (($lang === 'sw') ? $roles[$key]['sw'] : $roles[$key]['en']);
    }
}
if (!function_exists('vayuma_role_is_licensed')) {
    function vayuma_role_is_licensed(?string $role): bool
    {
        $key = strtolower(trim((string)$role));
        return (bool)(vayuma_roles()[$key]['licensed'] ?? false);
    }
}
if (!function_exists('vayuma_role_inquiry_cta')) {
    function vayuma_role_inquiry_cta(?string $role, ?string $lang = null): string
    {
        $key = strtolower(trim((string)$role));
        $roles = vayuma_roles();
        if (!isset($roles[$key])) return $lang === 'sw' ? 'Tuma ujumbe' : 'Send message';
        return ($lang === 'sw') ? $roles[$key]['cta_sw'] : $roles[$key]['cta_en'];
    }
}
if (!function_exists('vayuma_role_keys')) {
    function vayuma_role_keys(): array
    {
        return array_keys(vayuma_roles());
    }
}
