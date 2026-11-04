<?php
/**
 * ISO 3166-1 (countries) and ISO 4217 (currencies) lookup lists.
 *
 * Static data used to render friendly dropdowns while storing the plain ISO
 * codes Google-for-Jobs schema expects. Country names are translatable;
 * currency names are not localised by this plugin.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Static ISO lookup tables.
 */
final class Iso {

	/**
	 * ISO 3166-1 alpha-2 code => English short country name: the msgids
	 * {@see countries()} translates. `IsoTest` fails when the two lists differ.
	 */
	const ENGLISH_COUNTRIES = array(
		'AF' => 'Afghanistan',
		'AX' => 'Åland Islands',
		'AL' => 'Albania',
		'DZ' => 'Algeria',
		'AS' => 'American Samoa',
		'AD' => 'Andorra',
		'AO' => 'Angola',
		'AI' => 'Anguilla',
		'AQ' => 'Antarctica',
		'AG' => 'Antigua and Barbuda',
		'AR' => 'Argentina',
		'AM' => 'Armenia',
		'AW' => 'Aruba',
		'AU' => 'Australia',
		'AT' => 'Austria',
		'AZ' => 'Azerbaijan',
		'BS' => 'Bahamas',
		'BH' => 'Bahrain',
		'BD' => 'Bangladesh',
		'BB' => 'Barbados',
		'BY' => 'Belarus',
		'BE' => 'Belgium',
		'BZ' => 'Belize',
		'BJ' => 'Benin',
		'BM' => 'Bermuda',
		'BT' => 'Bhutan',
		'BO' => 'Bolivia',
		'BQ' => 'Bonaire, Sint Eustatius and Saba',
		'BA' => 'Bosnia and Herzegovina',
		'BW' => 'Botswana',
		'BV' => 'Bouvet Island',
		'BR' => 'Brazil',
		'IO' => 'British Indian Ocean Territory',
		'BN' => 'Brunei Darussalam',
		'BG' => 'Bulgaria',
		'BF' => 'Burkina Faso',
		'BI' => 'Burundi',
		'CV' => 'Cabo Verde',
		'KH' => 'Cambodia',
		'CM' => 'Cameroon',
		'CA' => 'Canada',
		'KY' => 'Cayman Islands',
		'CF' => 'Central African Republic',
		'TD' => 'Chad',
		'CL' => 'Chile',
		'CN' => 'China',
		'CX' => 'Christmas Island',
		'CC' => 'Cocos (Keeling) Islands',
		'CO' => 'Colombia',
		'KM' => 'Comoros',
		'CG' => 'Congo',
		'CD' => 'Congo (Democratic Republic)',
		'CK' => 'Cook Islands',
		'CR' => 'Costa Rica',
		'CI' => "Côte d'Ivoire",
		'HR' => 'Croatia',
		'CU' => 'Cuba',
		'CW' => 'Curaçao',
		'CY' => 'Cyprus',
		'CZ' => 'Czechia',
		'DK' => 'Denmark',
		'DJ' => 'Djibouti',
		'DM' => 'Dominica',
		'DO' => 'Dominican Republic',
		'EC' => 'Ecuador',
		'EG' => 'Egypt',
		'SV' => 'El Salvador',
		'GQ' => 'Equatorial Guinea',
		'ER' => 'Eritrea',
		'EE' => 'Estonia',
		'SZ' => 'Eswatini',
		'ET' => 'Ethiopia',
		'FK' => 'Falkland Islands',
		'FO' => 'Faroe Islands',
		'FJ' => 'Fiji',
		'FI' => 'Finland',
		'FR' => 'France',
		'GF' => 'French Guiana',
		'PF' => 'French Polynesia',
		'TF' => 'French Southern Territories',
		'GA' => 'Gabon',
		'GM' => 'Gambia',
		'GE' => 'Georgia',
		'DE' => 'Germany',
		'GH' => 'Ghana',
		'GI' => 'Gibraltar',
		'GR' => 'Greece',
		'GL' => 'Greenland',
		'GD' => 'Grenada',
		'GP' => 'Guadeloupe',
		'GU' => 'Guam',
		'GT' => 'Guatemala',
		'GG' => 'Guernsey',
		'GN' => 'Guinea',
		'GW' => 'Guinea-Bissau',
		'GY' => 'Guyana',
		'HT' => 'Haiti',
		'HM' => 'Heard Island and McDonald Islands',
		'VA' => 'Holy See',
		'HN' => 'Honduras',
		'HK' => 'Hong Kong',
		'HU' => 'Hungary',
		'IS' => 'Iceland',
		'IN' => 'India',
		'ID' => 'Indonesia',
		'IR' => 'Iran',
		'IQ' => 'Iraq',
		'IE' => 'Ireland',
		'IM' => 'Isle of Man',
		'IL' => 'Israel',
		'IT' => 'Italy',
		'JM' => 'Jamaica',
		'JP' => 'Japan',
		'JE' => 'Jersey',
		'JO' => 'Jordan',
		'KZ' => 'Kazakhstan',
		'KE' => 'Kenya',
		'KI' => 'Kiribati',
		'KP' => 'North Korea',
		'KR' => 'South Korea',
		'KW' => 'Kuwait',
		'KG' => 'Kyrgyzstan',
		'LA' => 'Laos',
		'LV' => 'Latvia',
		'LB' => 'Lebanon',
		'LS' => 'Lesotho',
		'LR' => 'Liberia',
		'LY' => 'Libya',
		'LI' => 'Liechtenstein',
		'LT' => 'Lithuania',
		'LU' => 'Luxembourg',
		'MO' => 'Macao',
		'MG' => 'Madagascar',
		'MW' => 'Malawi',
		'MY' => 'Malaysia',
		'MV' => 'Maldives',
		'ML' => 'Mali',
		'MT' => 'Malta',
		'MH' => 'Marshall Islands',
		'MQ' => 'Martinique',
		'MR' => 'Mauritania',
		'MU' => 'Mauritius',
		'YT' => 'Mayotte',
		'MX' => 'Mexico',
		'FM' => 'Micronesia',
		'MD' => 'Moldova',
		'MC' => 'Monaco',
		'MN' => 'Mongolia',
		'ME' => 'Montenegro',
		'MS' => 'Montserrat',
		'MA' => 'Morocco',
		'MZ' => 'Mozambique',
		'MM' => 'Myanmar',
		'NA' => 'Namibia',
		'NR' => 'Nauru',
		'NP' => 'Nepal',
		'NL' => 'Netherlands',
		'NC' => 'New Caledonia',
		'NZ' => 'New Zealand',
		'NI' => 'Nicaragua',
		'NE' => 'Niger',
		'NG' => 'Nigeria',
		'NU' => 'Niue',
		'NF' => 'Norfolk Island',
		'MK' => 'North Macedonia',
		'MP' => 'Northern Mariana Islands',
		'NO' => 'Norway',
		'OM' => 'Oman',
		'PK' => 'Pakistan',
		'PW' => 'Palau',
		'PS' => 'Palestine',
		'PA' => 'Panama',
		'PG' => 'Papua New Guinea',
		'PY' => 'Paraguay',
		'PE' => 'Peru',
		'PH' => 'Philippines',
		'PN' => 'Pitcairn',
		'PL' => 'Poland',
		'PT' => 'Portugal',
		'PR' => 'Puerto Rico',
		'QA' => 'Qatar',
		'RE' => 'Réunion',
		'RO' => 'Romania',
		'RU' => 'Russia',
		'RW' => 'Rwanda',
		'BL' => 'Saint Barthélemy',
		'SH' => 'Saint Helena',
		'KN' => 'Saint Kitts and Nevis',
		'LC' => 'Saint Lucia',
		'MF' => 'Saint Martin',
		'PM' => 'Saint Pierre and Miquelon',
		'VC' => 'Saint Vincent and the Grenadines',
		'WS' => 'Samoa',
		'SM' => 'San Marino',
		'ST' => 'Sao Tome and Principe',
		'SA' => 'Saudi Arabia',
		'SN' => 'Senegal',
		'RS' => 'Serbia',
		'SC' => 'Seychelles',
		'SL' => 'Sierra Leone',
		'SG' => 'Singapore',
		'SX' => 'Sint Maarten',
		'SK' => 'Slovakia',
		'SI' => 'Slovenia',
		'SB' => 'Solomon Islands',
		'SO' => 'Somalia',
		'ZA' => 'South Africa',
		'GS' => 'South Georgia and the South Sandwich Islands',
		'SS' => 'South Sudan',
		'ES' => 'Spain',
		'LK' => 'Sri Lanka',
		'SD' => 'Sudan',
		'SR' => 'Suriname',
		'SJ' => 'Svalbard and Jan Mayen',
		'SE' => 'Sweden',
		'CH' => 'Switzerland',
		'SY' => 'Syria',
		'TW' => 'Taiwan',
		'TJ' => 'Tajikistan',
		'TZ' => 'Tanzania',
		'TH' => 'Thailand',
		'TL' => 'Timor-Leste',
		'TG' => 'Togo',
		'TK' => 'Tokelau',
		'TO' => 'Tonga',
		'TT' => 'Trinidad and Tobago',
		'TN' => 'Tunisia',
		'TR' => 'Türkiye',
		'TM' => 'Turkmenistan',
		'TC' => 'Turks and Caicos Islands',
		'TV' => 'Tuvalu',
		'UG' => 'Uganda',
		'UA' => 'Ukraine',
		'AE' => 'United Arab Emirates',
		'GB' => 'United Kingdom',
		'US' => 'United States',
		'UM' => 'United States Minor Outlying Islands',
		'UY' => 'Uruguay',
		'UZ' => 'Uzbekistan',
		'VU' => 'Vanuatu',
		'VE' => 'Venezuela',
		'VN' => 'Vietnam',
		'VG' => 'Virgin Islands (British)',
		'VI' => 'Virgin Islands (U.S.)',
		'WF' => 'Wallis and Futuna',
		'EH' => 'Western Sahara',
		'YE' => 'Yemen',
		'ZM' => 'Zambia',
		'ZW' => 'Zimbabwe',
	);

	/**
	 * ISO 3166-1 alpha-2 code => short country name in the current locale,
	 * sorted by that name as the locale sorts it.
	 *
	 * The English names are the msgids; {@see english_countries()} returns
	 * them untranslated for code that matches text written in English. Built
	 * once per locale ({@see determine_locale()}), so a request that switches
	 * locale (an email in the candidate's language) gets its own names.
	 *
	 * @return array<string, string>
	 */
	public static function countries() {
		static $cache = array();
		$locale       = function_exists( 'determine_locale' ) ? (string) determine_locale() : 'en_US';
		if ( ! isset( $cache[ $locale ] ) ) {
			$cache[ $locale ] = self::sorted( self::translated_countries(), $locale );
		}

		return $cache[ $locale ];
	}

	/**
	 * Names sorted for a locale: with ext-intl, by its Collator for that
	 * locale (Hebrew, accented and non-Latin names in their own order);
	 * without it, case-insensitive natural order. Keys (the codes) are kept.
	 *
	 * @param array<string, string> $names  Code => name.
	 * @param string                $locale WordPress locale, e.g. `he_IL`.
	 * @return array<string, string>
	 */
	private static function sorted( array $names, $locale ) {
		$collator = class_exists( 'Collator' ) ? \Collator::create( (string) $locale ) : null;
		if ( $collator instanceof \Collator ) {
			uasort( $names, array( $collator, 'compare' ) );
		} else {
			uasort( $names, 'strnatcasecmp' );
		}

		return $names;
	}

	/**
	 * Code => name through the translation functions, in table order.
	 *
	 * @return array<string, string>
	 */
	private static function translated_countries() {
		// Translatable display names (the codes are what is stored): a
		// Hebrew careers page listed every country in English.
		return array(
			'AF' => __( 'Afghanistan', 'vakanssi' ),
			'AX' => __( 'Åland Islands', 'vakanssi' ),
			'AL' => __( 'Albania', 'vakanssi' ),
			'DZ' => __( 'Algeria', 'vakanssi' ),
			'AS' => __( 'American Samoa', 'vakanssi' ),
			'AD' => __( 'Andorra', 'vakanssi' ),
			'AO' => __( 'Angola', 'vakanssi' ),
			'AI' => __( 'Anguilla', 'vakanssi' ),
			'AQ' => __( 'Antarctica', 'vakanssi' ),
			'AG' => __( 'Antigua and Barbuda', 'vakanssi' ),
			'AR' => __( 'Argentina', 'vakanssi' ),
			'AM' => __( 'Armenia', 'vakanssi' ),
			'AW' => __( 'Aruba', 'vakanssi' ),
			'AU' => __( 'Australia', 'vakanssi' ),
			'AT' => __( 'Austria', 'vakanssi' ),
			'AZ' => __( 'Azerbaijan', 'vakanssi' ),
			'BS' => __( 'Bahamas', 'vakanssi' ),
			'BH' => __( 'Bahrain', 'vakanssi' ),
			'BD' => __( 'Bangladesh', 'vakanssi' ),
			'BB' => __( 'Barbados', 'vakanssi' ),
			'BY' => __( 'Belarus', 'vakanssi' ),
			'BE' => __( 'Belgium', 'vakanssi' ),
			'BZ' => __( 'Belize', 'vakanssi' ),
			'BJ' => __( 'Benin', 'vakanssi' ),
			'BM' => __( 'Bermuda', 'vakanssi' ),
			'BT' => __( 'Bhutan', 'vakanssi' ),
			'BO' => __( 'Bolivia', 'vakanssi' ),
			'BQ' => __( 'Bonaire, Sint Eustatius and Saba', 'vakanssi' ),
			'BA' => __( 'Bosnia and Herzegovina', 'vakanssi' ),
			'BW' => __( 'Botswana', 'vakanssi' ),
			'BV' => __( 'Bouvet Island', 'vakanssi' ),
			'BR' => __( 'Brazil', 'vakanssi' ),
			'IO' => __( 'British Indian Ocean Territory', 'vakanssi' ),
			'BN' => __( 'Brunei Darussalam', 'vakanssi' ),
			'BG' => __( 'Bulgaria', 'vakanssi' ),
			'BF' => __( 'Burkina Faso', 'vakanssi' ),
			'BI' => __( 'Burundi', 'vakanssi' ),
			'CV' => __( 'Cabo Verde', 'vakanssi' ),
			'KH' => __( 'Cambodia', 'vakanssi' ),
			'CM' => __( 'Cameroon', 'vakanssi' ),
			'CA' => __( 'Canada', 'vakanssi' ),
			'KY' => __( 'Cayman Islands', 'vakanssi' ),
			'CF' => __( 'Central African Republic', 'vakanssi' ),
			'TD' => __( 'Chad', 'vakanssi' ),
			'CL' => __( 'Chile', 'vakanssi' ),
			'CN' => __( 'China', 'vakanssi' ),
			'CX' => __( 'Christmas Island', 'vakanssi' ),
			'CC' => __( 'Cocos (Keeling) Islands', 'vakanssi' ),
			'CO' => __( 'Colombia', 'vakanssi' ),
			'KM' => __( 'Comoros', 'vakanssi' ),
			'CG' => __( 'Congo', 'vakanssi' ),
			'CD' => __( 'Congo (Democratic Republic)', 'vakanssi' ),
			'CK' => __( 'Cook Islands', 'vakanssi' ),
			'CR' => __( 'Costa Rica', 'vakanssi' ),
			'CI' => __( "Côte d'Ivoire", 'vakanssi' ),
			'HR' => __( 'Croatia', 'vakanssi' ),
			'CU' => __( 'Cuba', 'vakanssi' ),
			'CW' => __( 'Curaçao', 'vakanssi' ),
			'CY' => __( 'Cyprus', 'vakanssi' ),
			'CZ' => __( 'Czechia', 'vakanssi' ),
			'DK' => __( 'Denmark', 'vakanssi' ),
			'DJ' => __( 'Djibouti', 'vakanssi' ),
			'DM' => __( 'Dominica', 'vakanssi' ),
			'DO' => __( 'Dominican Republic', 'vakanssi' ),
			'EC' => __( 'Ecuador', 'vakanssi' ),
			'EG' => __( 'Egypt', 'vakanssi' ),
			'SV' => __( 'El Salvador', 'vakanssi' ),
			'GQ' => __( 'Equatorial Guinea', 'vakanssi' ),
			'ER' => __( 'Eritrea', 'vakanssi' ),
			'EE' => __( 'Estonia', 'vakanssi' ),
			'SZ' => __( 'Eswatini', 'vakanssi' ),
			'ET' => __( 'Ethiopia', 'vakanssi' ),
			'FK' => __( 'Falkland Islands', 'vakanssi' ),
			'FO' => __( 'Faroe Islands', 'vakanssi' ),
			'FJ' => __( 'Fiji', 'vakanssi' ),
			'FI' => __( 'Finland', 'vakanssi' ),
			'FR' => __( 'France', 'vakanssi' ),
			'GF' => __( 'French Guiana', 'vakanssi' ),
			'PF' => __( 'French Polynesia', 'vakanssi' ),
			'TF' => __( 'French Southern Territories', 'vakanssi' ),
			'GA' => __( 'Gabon', 'vakanssi' ),
			'GM' => __( 'Gambia', 'vakanssi' ),
			'GE' => __( 'Georgia', 'vakanssi' ),
			'DE' => __( 'Germany', 'vakanssi' ),
			'GH' => __( 'Ghana', 'vakanssi' ),
			'GI' => __( 'Gibraltar', 'vakanssi' ),
			'GR' => __( 'Greece', 'vakanssi' ),
			'GL' => __( 'Greenland', 'vakanssi' ),
			'GD' => __( 'Grenada', 'vakanssi' ),
			'GP' => __( 'Guadeloupe', 'vakanssi' ),
			'GU' => __( 'Guam', 'vakanssi' ),
			'GT' => __( 'Guatemala', 'vakanssi' ),
			'GG' => __( 'Guernsey', 'vakanssi' ),
			'GN' => __( 'Guinea', 'vakanssi' ),
			'GW' => __( 'Guinea-Bissau', 'vakanssi' ),
			'GY' => __( 'Guyana', 'vakanssi' ),
			'HT' => __( 'Haiti', 'vakanssi' ),
			'HM' => __( 'Heard Island and McDonald Islands', 'vakanssi' ),
			'VA' => __( 'Holy See', 'vakanssi' ),
			'HN' => __( 'Honduras', 'vakanssi' ),
			'HK' => __( 'Hong Kong', 'vakanssi' ),
			'HU' => __( 'Hungary', 'vakanssi' ),
			'IS' => __( 'Iceland', 'vakanssi' ),
			'IN' => __( 'India', 'vakanssi' ),
			'ID' => __( 'Indonesia', 'vakanssi' ),
			'IR' => __( 'Iran', 'vakanssi' ),
			'IQ' => __( 'Iraq', 'vakanssi' ),
			'IE' => __( 'Ireland', 'vakanssi' ),
			'IM' => __( 'Isle of Man', 'vakanssi' ),
			'IL' => __( 'Israel', 'vakanssi' ),
			'IT' => __( 'Italy', 'vakanssi' ),
			'JM' => __( 'Jamaica', 'vakanssi' ),
			'JP' => __( 'Japan', 'vakanssi' ),
			'JE' => __( 'Jersey', 'vakanssi' ),
			'JO' => __( 'Jordan', 'vakanssi' ),
			'KZ' => __( 'Kazakhstan', 'vakanssi' ),
			'KE' => __( 'Kenya', 'vakanssi' ),
			'KI' => __( 'Kiribati', 'vakanssi' ),
			'KP' => __( 'North Korea', 'vakanssi' ),
			'KR' => __( 'South Korea', 'vakanssi' ),
			'KW' => __( 'Kuwait', 'vakanssi' ),
			'KG' => __( 'Kyrgyzstan', 'vakanssi' ),
			'LA' => __( 'Laos', 'vakanssi' ),
			'LV' => __( 'Latvia', 'vakanssi' ),
			'LB' => __( 'Lebanon', 'vakanssi' ),
			'LS' => __( 'Lesotho', 'vakanssi' ),
			'LR' => __( 'Liberia', 'vakanssi' ),
			'LY' => __( 'Libya', 'vakanssi' ),
			'LI' => __( 'Liechtenstein', 'vakanssi' ),
			'LT' => __( 'Lithuania', 'vakanssi' ),
			'LU' => __( 'Luxembourg', 'vakanssi' ),
			'MO' => __( 'Macao', 'vakanssi' ),
			'MG' => __( 'Madagascar', 'vakanssi' ),
			'MW' => __( 'Malawi', 'vakanssi' ),
			'MY' => __( 'Malaysia', 'vakanssi' ),
			'MV' => __( 'Maldives', 'vakanssi' ),
			'ML' => __( 'Mali', 'vakanssi' ),
			'MT' => __( 'Malta', 'vakanssi' ),
			'MH' => __( 'Marshall Islands', 'vakanssi' ),
			'MQ' => __( 'Martinique', 'vakanssi' ),
			'MR' => __( 'Mauritania', 'vakanssi' ),
			'MU' => __( 'Mauritius', 'vakanssi' ),
			'YT' => __( 'Mayotte', 'vakanssi' ),
			'MX' => __( 'Mexico', 'vakanssi' ),
			'FM' => __( 'Micronesia', 'vakanssi' ),
			'MD' => __( 'Moldova', 'vakanssi' ),
			'MC' => __( 'Monaco', 'vakanssi' ),
			'MN' => __( 'Mongolia', 'vakanssi' ),
			'ME' => __( 'Montenegro', 'vakanssi' ),
			'MS' => __( 'Montserrat', 'vakanssi' ),
			'MA' => __( 'Morocco', 'vakanssi' ),
			'MZ' => __( 'Mozambique', 'vakanssi' ),
			'MM' => __( 'Myanmar', 'vakanssi' ),
			'NA' => __( 'Namibia', 'vakanssi' ),
			'NR' => __( 'Nauru', 'vakanssi' ),
			'NP' => __( 'Nepal', 'vakanssi' ),
			'NL' => __( 'Netherlands', 'vakanssi' ),
			'NC' => __( 'New Caledonia', 'vakanssi' ),
			'NZ' => __( 'New Zealand', 'vakanssi' ),
			'NI' => __( 'Nicaragua', 'vakanssi' ),
			'NE' => __( 'Niger', 'vakanssi' ),
			'NG' => __( 'Nigeria', 'vakanssi' ),
			'NU' => __( 'Niue', 'vakanssi' ),
			'NF' => __( 'Norfolk Island', 'vakanssi' ),
			'MK' => __( 'North Macedonia', 'vakanssi' ),
			'MP' => __( 'Northern Mariana Islands', 'vakanssi' ),
			'NO' => __( 'Norway', 'vakanssi' ),
			'OM' => __( 'Oman', 'vakanssi' ),
			'PK' => __( 'Pakistan', 'vakanssi' ),
			'PW' => __( 'Palau', 'vakanssi' ),
			'PS' => __( 'Palestine', 'vakanssi' ),
			'PA' => __( 'Panama', 'vakanssi' ),
			'PG' => __( 'Papua New Guinea', 'vakanssi' ),
			'PY' => __( 'Paraguay', 'vakanssi' ),
			'PE' => __( 'Peru', 'vakanssi' ),
			'PH' => __( 'Philippines', 'vakanssi' ),
			'PN' => __( 'Pitcairn', 'vakanssi' ),
			'PL' => __( 'Poland', 'vakanssi' ),
			'PT' => __( 'Portugal', 'vakanssi' ),
			'PR' => __( 'Puerto Rico', 'vakanssi' ),
			'QA' => __( 'Qatar', 'vakanssi' ),
			'RE' => __( 'Réunion', 'vakanssi' ),
			'RO' => __( 'Romania', 'vakanssi' ),
			'RU' => __( 'Russia', 'vakanssi' ),
			'RW' => __( 'Rwanda', 'vakanssi' ),
			'BL' => __( 'Saint Barthélemy', 'vakanssi' ),
			'SH' => __( 'Saint Helena', 'vakanssi' ),
			'KN' => __( 'Saint Kitts and Nevis', 'vakanssi' ),
			'LC' => __( 'Saint Lucia', 'vakanssi' ),
			'MF' => __( 'Saint Martin', 'vakanssi' ),
			'PM' => __( 'Saint Pierre and Miquelon', 'vakanssi' ),
			'VC' => __( 'Saint Vincent and the Grenadines', 'vakanssi' ),
			'WS' => __( 'Samoa', 'vakanssi' ),
			'SM' => __( 'San Marino', 'vakanssi' ),
			'ST' => __( 'Sao Tome and Principe', 'vakanssi' ),
			'SA' => __( 'Saudi Arabia', 'vakanssi' ),
			'SN' => __( 'Senegal', 'vakanssi' ),
			'RS' => __( 'Serbia', 'vakanssi' ),
			'SC' => __( 'Seychelles', 'vakanssi' ),
			'SL' => __( 'Sierra Leone', 'vakanssi' ),
			'SG' => __( 'Singapore', 'vakanssi' ),
			'SX' => __( 'Sint Maarten', 'vakanssi' ),
			'SK' => __( 'Slovakia', 'vakanssi' ),
			'SI' => __( 'Slovenia', 'vakanssi' ),
			'SB' => __( 'Solomon Islands', 'vakanssi' ),
			'SO' => __( 'Somalia', 'vakanssi' ),
			'ZA' => __( 'South Africa', 'vakanssi' ),
			'GS' => __( 'South Georgia and the South Sandwich Islands', 'vakanssi' ),
			'SS' => __( 'South Sudan', 'vakanssi' ),
			'ES' => __( 'Spain', 'vakanssi' ),
			'LK' => __( 'Sri Lanka', 'vakanssi' ),
			'SD' => __( 'Sudan', 'vakanssi' ),
			'SR' => __( 'Suriname', 'vakanssi' ),
			'SJ' => __( 'Svalbard and Jan Mayen', 'vakanssi' ),
			'SE' => __( 'Sweden', 'vakanssi' ),
			'CH' => __( 'Switzerland', 'vakanssi' ),
			'SY' => __( 'Syria', 'vakanssi' ),
			'TW' => __( 'Taiwan', 'vakanssi' ),
			'TJ' => __( 'Tajikistan', 'vakanssi' ),
			'TZ' => __( 'Tanzania', 'vakanssi' ),
			'TH' => __( 'Thailand', 'vakanssi' ),
			'TL' => __( 'Timor-Leste', 'vakanssi' ),
			'TG' => __( 'Togo', 'vakanssi' ),
			'TK' => __( 'Tokelau', 'vakanssi' ),
			'TO' => __( 'Tonga', 'vakanssi' ),
			'TT' => __( 'Trinidad and Tobago', 'vakanssi' ),
			'TN' => __( 'Tunisia', 'vakanssi' ),
			'TR' => __( 'Türkiye', 'vakanssi' ),
			'TM' => __( 'Turkmenistan', 'vakanssi' ),
			'TC' => __( 'Turks and Caicos Islands', 'vakanssi' ),
			'TV' => __( 'Tuvalu', 'vakanssi' ),
			'UG' => __( 'Uganda', 'vakanssi' ),
			'UA' => __( 'Ukraine', 'vakanssi' ),
			'AE' => __( 'United Arab Emirates', 'vakanssi' ),
			'GB' => __( 'United Kingdom', 'vakanssi' ),
			'US' => __( 'United States', 'vakanssi' ),
			'UM' => __( 'United States Minor Outlying Islands', 'vakanssi' ),
			'UY' => __( 'Uruguay', 'vakanssi' ),
			'UZ' => __( 'Uzbekistan', 'vakanssi' ),
			'VU' => __( 'Vanuatu', 'vakanssi' ),
			'VE' => __( 'Venezuela', 'vakanssi' ),
			'VN' => __( 'Vietnam', 'vakanssi' ),
			'VG' => __( 'Virgin Islands (British)', 'vakanssi' ),
			'VI' => __( 'Virgin Islands (U.S.)', 'vakanssi' ),
			'WF' => __( 'Wallis and Futuna', 'vakanssi' ),
			'EH' => __( 'Western Sahara', 'vakanssi' ),
			'YE' => __( 'Yemen', 'vakanssi' ),
			'ZM' => __( 'Zambia', 'vakanssi' ),
			'ZW' => __( 'Zimbabwe', 'vakanssi' ),
		);
	}

	/**
	 * ISO 3166-1 alpha-2 code => English short country name, whatever the
	 * site's language.
	 *
	 * For matching text that is written in English whatever language the
	 * site is in, such as the country in an imported job's location
	 * ({@see \Vakanssi\Modules\Import\LocationCountry}).
	 *
	 * @return array<string, string>
	 */
	public static function english_countries() {
		return self::ENGLISH_COUNTRIES;
	}

	/**
	 * Display name for one ISO 3166-1 alpha-2 code.
	 *
	 * Jobs store the bare code because that is what Google-for-Jobs schema
	 * expects, but a candidate reading "Helsinki, FI" is being handed our
	 * storage format: the apply form on the same page already says "Finland".
	 * A code we do not recognise comes back unchanged rather than disappearing,
	 * so an importer that writes something unexpected loses no information.
	 *
	 * Cheap per call: countries() builds the names once per locale, and the
	 * listing calls this once per row.
	 *
	 * @param string $code ISO alpha-2 code.
	 * @return string Country name, or the code itself when unknown.
	 */
	public static function country_name( $code ) {
		$map  = self::countries();
		$code = strtoupper( trim( (string) $code ) );

		return isset( $map[ $code ] ) ? $map[ $code ] : $code;
	}

	/**
	 * Display names for a list of ISO alpha-2 codes, in order.
	 *
	 * @param array<int, string> $codes ISO alpha-2 codes.
	 * @return array<int, string> Names (unknown codes kept as-is, blanks dropped).
	 */
	public static function country_names( array $codes ) {
		$names = array();
		foreach ( $codes as $code ) {
			$name = self::country_name( $code );
			if ( '' !== $name ) {
				$names[] = $name;
			}
		}

		return $names;
	}

	/**
	 * Common ISO 4217 currency code => "CODE — Name".
	 *
	 * @return array<string, string>
	 */
	public static function currencies() {
		$codes = array(
			'AUD' => 'Australian Dollar',
			'BRL' => 'Brazilian Real',
			'CAD' => 'Canadian Dollar',
			'CHF' => 'Swiss Franc',
			'CNY' => 'Chinese Yuan',
			'CZK' => 'Czech Koruna',
			'DKK' => 'Danish Krone',
			'EUR' => 'Euro',
			'GBP' => 'Pound Sterling',
			'HKD' => 'Hong Kong Dollar',
			'HUF' => 'Hungarian Forint',
			'IDR' => 'Indonesian Rupiah',
			'ILS' => 'Israeli New Shekel',
			'INR' => 'Indian Rupee',
			'JPY' => 'Japanese Yen',
			'KRW' => 'South Korean Won',
			'MXN' => 'Mexican Peso',
			'MYR' => 'Malaysian Ringgit',
			'NOK' => 'Norwegian Krone',
			'NZD' => 'New Zealand Dollar',
			'PHP' => 'Philippine Peso',
			'PLN' => 'Polish Zloty',
			'RON' => 'Romanian Leu',
			'RUB' => 'Russian Ruble',
			'SAR' => 'Saudi Riyal',
			'SEK' => 'Swedish Krona',
			'SGD' => 'Singapore Dollar',
			'THB' => 'Thai Baht',
			'TRY' => 'Turkish Lira',
			'TWD' => 'New Taiwan Dollar',
			'UAH' => 'Ukrainian Hryvnia',
			'USD' => 'US Dollar',
			'ZAR' => 'South African Rand',
			'AED' => 'UAE Dirham',
			'EGP' => 'Egyptian Pound',
			'NGN' => 'Nigerian Naira',
		);
		$out   = array();
		foreach ( $codes as $code => $name ) {
			$out[ $code ] = $code . ' · ' . $name;
		}
		return $out;
	}
}
