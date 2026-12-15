<?php
/**
 * Language catalogue. Unlimited languages, all free.
 *
 * code => [ English name, native name, WordPress locale, BCP-47 tag, rtl ]
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Languages {

	private static $list = array(
		'af'    => array( 'Afrikaans', 'Afrikaans', 'af', 'af', false ),
		'am'    => array( 'Amharic', 'አማርኛ', 'am', 'am', false ),
		'ar'    => array( 'Arabic', 'العربية', 'ar', 'ar', true ),
		'az'    => array( 'Azerbaijani', 'Azərbaycan dili', 'az', 'az', false ),
		'be'    => array( 'Belarusian', 'Беларуская', 'bel', 'be', false ),
		'bg'    => array( 'Bulgarian', 'Български', 'bg_BG', 'bg', false ),
		'bn'    => array( 'Bengali', 'বাংলা', 'bn_BD', 'bn', false ),
		'bs'    => array( 'Bosnian', 'Bosanski', 'bs_BA', 'bs', false ),
		'ca'    => array( 'Catalan', 'Català', 'ca', 'ca', false ),
		'cs'    => array( 'Czech', 'Čeština', 'cs_CZ', 'cs', false ),
		'cy'    => array( 'Welsh', 'Cymraeg', 'cy', 'cy', false ),
		'da'    => array( 'Danish', 'Dansk', 'da_DK', 'da', false ),
		'de'    => array( 'German', 'Deutsch', 'de_DE', 'de', false ),
		'de-ch' => array( 'German (Switzerland)', 'Deutsch (Schweiz)', 'de_CH', 'de-CH', false ),
		'el'    => array( 'Greek', 'Ελληνικά', 'el', 'el', false ),
		'en'    => array( 'English', 'English', 'en_US', 'en', false ),
		'en-gb' => array( 'English (UK)', 'English (UK)', 'en_GB', 'en-GB', false ),
		'eo'    => array( 'Esperanto', 'Esperanto', 'eo', 'eo', false ),
		'es'    => array( 'Spanish', 'Español', 'es_ES', 'es', false ),
		'es-mx' => array( 'Spanish (Mexico)', 'Español de México', 'es_MX', 'es-MX', false ),
		'et'    => array( 'Estonian', 'Eesti', 'et', 'et', false ),
		'eu'    => array( 'Basque', 'Euskara', 'eu', 'eu', false ),
		'fa'    => array( 'Persian', 'فارسی', 'fa_IR', 'fa', true ),
		'fi'    => array( 'Finnish', 'Suomi', 'fi', 'fi', false ),
		'fr'    => array( 'French', 'Français', 'fr_FR', 'fr', false ),
		'fr-ca' => array( 'French (Canada)', 'Français du Canada', 'fr_CA', 'fr-CA', false ),
		'ga'    => array( 'Irish', 'Gaeilge', 'ga', 'ga', false ),
		'gl'    => array( 'Galician', 'Galego', 'gl_ES', 'gl', false ),
		'gu'    => array( 'Gujarati', 'ગુજરાતી', 'gu', 'gu', false ),
		'he'    => array( 'Hebrew', 'עברית', 'he_IL', 'he', true ),
		'hi'    => array( 'Hindi', 'हिन्दी', 'hi_IN', 'hi', false ),
		'hr'    => array( 'Croatian', 'Hrvatski', 'hr', 'hr', false ),
		'hu'    => array( 'Hungarian', 'Magyar', 'hu_HU', 'hu', false ),
		'hy'    => array( 'Armenian', 'Հայերեն', 'hy', 'hy', false ),
		'id'    => array( 'Indonesian', 'Bahasa Indonesia', 'id_ID', 'id', false ),
		'is'    => array( 'Icelandic', 'Íslenska', 'is_IS', 'is', false ),
		'it'    => array( 'Italian', 'Italiano', 'it_IT', 'it', false ),
		'ja'    => array( 'Japanese', '日本語', 'ja', 'ja', false ),
		'ka'    => array( 'Georgian', 'ქართული', 'ka_GE', 'ka', false ),
		'kk'    => array( 'Kazakh', 'Қазақ тілі', 'kk', 'kk', false ),
		'km'    => array( 'Khmer', 'ភាសាខ្មែរ', 'km', 'km', false ),
		'kn'    => array( 'Kannada', 'ಕನ್ನಡ', 'kn', 'kn', false ),
		'ko'    => array( 'Korean', '한국어', 'ko_KR', 'ko', false ),
		'lt'    => array( 'Lithuanian', 'Lietuvių', 'lt_LT', 'lt', false ),
		'lv'    => array( 'Latvian', 'Latviešu', 'lv', 'lv', false ),
		'mk'    => array( 'Macedonian', 'Македонски', 'mk_MK', 'mk', false ),
		'ml'    => array( 'Malayalam', 'മലയാളം', 'ml_IN', 'ml', false ),
		'mn'    => array( 'Mongolian', 'Монгол', 'mn', 'mn', false ),
		'mr'    => array( 'Marathi', 'मराठी', 'mr', 'mr', false ),
		'ms'    => array( 'Malay', 'Bahasa Melayu', 'ms_MY', 'ms', false ),
		'nb'    => array( 'Norwegian (Bokmål)', 'Norsk bokmål', 'nb_NO', 'nb', false ),
		'ne'    => array( 'Nepali', 'नेपाली', 'ne_NP', 'ne', false ),
		'nl'    => array( 'Dutch', 'Nederlands', 'nl_NL', 'nl', false ),
		'pa'    => array( 'Punjabi', 'ਪੰਜਾਬੀ', 'pa_IN', 'pa', false ),
		'pl'    => array( 'Polish', 'Polski', 'pl_PL', 'pl', false ),
		'pt'    => array( 'Portuguese', 'Português', 'pt_PT', 'pt-PT', false ),
		'pt-br' => array( 'Portuguese (Brazil)', 'Português do Brasil', 'pt_BR', 'pt-BR', false ),
		'ro'    => array( 'Romanian', 'Română', 'ro_RO', 'ro', false ),
		'ru'    => array( 'Russian', 'Русский', 'ru_RU', 'ru', false ),
		'si'    => array( 'Sinhala', 'සිංහල', 'si_LK', 'si', false ),
		'sk'    => array( 'Slovak', 'Slovenčina', 'sk_SK', 'sk', false ),
		'sl'    => array( 'Slovenian', 'Slovenščina', 'sl_SI', 'sl', false ),
		'sq'    => array( 'Albanian', 'Shqip', 'sq', 'sq', false ),
		'sr'    => array( 'Serbian', 'Српски језик', 'sr_RS', 'sr', false ),
		'sv'    => array( 'Swedish', 'Svenska', 'sv_SE', 'sv', false ),
		'sw'    => array( 'Swahili', 'Kiswahili', 'sw', 'sw', false ),
		'ta'    => array( 'Tamil', 'தமிழ்', 'ta_IN', 'ta', false ),
		'te'    => array( 'Telugu', 'తెలుగు', 'te', 'te', false ),
		'th'    => array( 'Thai', 'ไทย', 'th', 'th', false ),
		'tl'    => array( 'Tagalog', 'Tagalog', 'tl', 'tl', false ),
		'tr'    => array( 'Turkish', 'Türkçe', 'tr_TR', 'tr', false ),
		'uk'    => array( 'Ukrainian', 'Українська', 'uk', 'uk', false ),
		'ur'    => array( 'Urdu', 'اردو', 'ur', 'ur', true ),
		'uz'    => array( 'Uzbek', 'O‘zbekcha', 'uz_UZ', 'uz', false ),
		'vi'    => array( 'Vietnamese', 'Tiếng Việt', 'vi', 'vi', false ),
		'zh'    => array( 'Chinese (Simplified)', '简体中文', 'zh_CN', 'zh-Hans', false ),
		'zh-tw' => array( 'Chinese (Traditional)', '繁體中文', 'zh_TW', 'zh-Hant', false ),
	);

	public static function all() {
		return apply_filters( 'tradupress_languages', self::$list );
	}

	public static function get( $code ) {
		$all = self::all();
		return isset( $all[ $code ] ) ? $all[ $code ] : null;
	}

	public static function name( $code, $native = false ) {
		$l = self::get( $code );
		return $l ? ( $native ? $l[1] : $l[0] ) : $code;
	}

	public static function locale( $code ) {
		$l = self::get( $code );
		return $l ? $l[2] : $code;
	}

	public static function tag( $code ) {
		$l = self::get( $code );
		return $l ? $l[3] : $code;
	}

	public static function is_rtl( $code ) {
		$l = self::get( $code );
		return $l ? (bool) $l[4] : false;
	}

	public static function code_from_locale( $locale ) {
		foreach ( self::all() as $code => $l ) {
			if ( $l[2] === $locale ) {
				return $code;
			}
		}
		$short = strtolower( substr( (string) $locale, 0, 2 ) );
		return self::get( $short ) ? $short : '';
	}

	/** Short engine-friendly language code. */
	public static function base( $code ) {
		return strtolower( strtok( $code, '-' ) );
	}
}
