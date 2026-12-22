<?php
/**
 * Notices packed PHP objects and code saved into a site, by pattern only.
 *
 * It never unpacks anything and never runs anything: it reads text and reports
 * what the text looks like. All pure: no WordPress calls.
 *
 * @package Sussie
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sussie_Packed_Detector {

	/** Characters of any one string that are looked at. */
	const SCAN_CAP = 262144;

	/** Deepest array level looked at (the top-level value is level 0). */
	const MAX_DEPTH = 8;

	/** Most items looked at in one scan. */
	const MAX_ITEMS = 2000;

	/**
	 * Packed object in a live string (the class name is group 1). The name is a PHP identifier (with
	 * backslashes), which is all PHP will unpack as a class name, so free text can never pass as a class name. It must not
	 * sit right after a letter, digit or underscore.
	 */
	const PACKED_PATTERN = '/(?:^|[^a-z0-9_])[OC]:[+]?\d+:"([A-Za-z_\x80-\xff\\\\][A-Za-z0-9_\x80-\xff\\\\]{0,254})":\d+:[{]/i';

	/** Any packed class name, anywhere in a string (the class name is group 1). */
	const CLASS_NAME_PATTERN = '/(?:^|[^a-z0-9_])[OC]:[+]?\d+:"([A-Za-z_\x80-\xff\\\\][A-Za-z0-9_\x80-\xff\\\\]{0,254})"/i';

	/** A packed string that holds a packed object (the class name is group 1). */
	const RAW_PACKED_PATTERN = '/(?:^|[^a-z0-9_])s:[+]?\d+:"[OC]:[+]?\d+:"([A-Za-z_\x80-\xff\\\\][A-Za-z0-9_\x80-\xff\\\\]{0,254})"/i';

	/**
	 * Classes that can be chained into running code when packed. Matched
	 * case-insensitively, as the whole name or as a suffix after a backslash.
	 */
	const DANGEROUS_CLASSES = array(
		'GuzzleHttp\Cookie\FileCookieJar',
		'Monolog\Handler\BufferHandler',
		'Monolog\Handler\SyslogUdpHandler',
		'Requests_Utility_FilteredIterator',
		'WpOrg\Requests\Utility\FilteredIterator',
		'WP_HTML_Token',
		'Symfony\Component\Process\Process',
	);

	/**
	 * Code markers, in report order: key => regex. Marker keys in SHORT_ONLY
	 * are only looked for in fields people type into.
	 */
	const CODE_MARKERS = array(
		'php_open'      => '/<\?php/i',
		'eval'          => '/\beval(?:\(\s*[\'"$a-z_]|\s+\(\s*[\'"$])/i',
		'assert'        => '/\bassert\s*\(\s*[\'"$]/i',
		'base64_decode' => '/\bbase64_decode\s*\(\s*[\'"$]/i',
		'gzinflate'     => '/\bgzinflate(?:\(\s*[\'"$a-z_]|\s+\(\s*[\'"$])/i',
		'str_rot13'     => '/\bstr_rot13\s*\(\s*[\'"$]/i',
		'shell'         => '/\b(?:system|shell_exec|passthru)(?:\(\s*[\'"$]|\s+\(\s*(?:\'[^\'\n]{0,200}\'|"[^"\n]{0,200}"|\$[a-z_]\w{0,64})\s*\)\s*(?:;|\?>))/i',
		'backtick_cmd'  => '/`\s*(?:wget|curl|bash|sh|nc|id|whoami|cat|chmod|python|perl|php)\b[^`]*`/i',
		'base64_blob'   => '#[A-Za-z0-9+/]{200,}={0,2}#i',
	);

	const SHORT_ONLY = array( 'backtick_cmd', 'base64_blob' );

	/**
	 * Looks through a live value (a string, an array or an object).
	 *
	 * @param mixed $value       Value to look at.
	 * @param bool  $short_field True for fields people type into.
	 * @return array<int, array{kind:string,name:string}>
	 */
	public static function scan( $value, bool $short_field ): array {
		$packed    = array();
		$dangerous = array();
		$code      = array();
		$items     = 0;

		self::walk( $value, $short_field, 0, $items, $packed, $dangerous, $code );

		return self::build( $packed, $dangerous, $code );
	}

	/**
	 * Looks through a value read straight from the database, still in
	 * WordPress's packed form. No code markers.
	 *
	 * @param string $raw Raw stored value.
	 * @return array<int, array{kind:string,name:string}>
	 */
	public static function scan_raw( string $raw ): array {
		$raw       = substr( $raw, 0, self::SCAN_CAP );
		$packed    = array();
		$dangerous = array();

		if ( preg_match_all( self::CLASS_NAME_PATTERN, $raw, $found ) ) {
			foreach ( $found[1] as $name ) {
				if ( self::is_dangerous_class( $name ) ) {
					$dangerous[ $name ] = true;
				}
			}
		}
		if ( preg_match_all( self::RAW_PACKED_PATTERN, $raw, $found ) ) {
			foreach ( $found[1] as $name ) {
				$packed[ $name ] = true;
			}
		}

		return self::build( $packed, $dangerous, array() );
	}

	/** Most PHP pieces collected from one value. */
	const MAX_PIECES = 500;

	/**
	 * The PHP pieces in a value, each reduced to a fingerprint, so two saves of the same code match however
	 * it was stored: spacing is ignored, and so are the backslashes JSON adds (Oxygen keeps its templates in
	 * JSON, with "\n" written as two characters). Walks like scan(), with the same limits. Never runs anything.
	 *
	 * @param mixed $value Value to look at.
	 * @return array<string, true> Fingerprint => true, sorted.
	 */
	public static function code_pieces( $value ): array {
		$pieces = array();
		$items  = 0;
		self::collect_pieces( $value, 0, $items, $pieces );
		ksort( $pieces );
		return $pieces;
	}

	/**
	 * The code marker keys a value holds, in table order. Packed objects are left out.
	 *
	 * @param mixed $value       Value to look at.
	 * @param bool  $short_field True for fields people type into.
	 * @return string[]
	 */
	public static function code_markers( $value, bool $short_field ): array {
		$names = array();
		foreach ( self::scan( $value, $short_field ) as $hit ) {
			if ( 'code' === $hit['kind'] ) {
				$names[] = $hit['name'];
			}
		}
		return $names;
	}

	/**
	 * @param mixed $value  Value.
	 * @param int   $depth  Current depth.
	 * @param int   $items  Items looked at so far.
	 * @param array $pieces Fingerprints found.
	 */
	private static function collect_pieces( $value, int $depth, int &$items, array &$pieces ): void {
		if ( $depth > self::MAX_DEPTH || $items >= self::MAX_ITEMS || count( $pieces ) >= self::MAX_PIECES ) {
			return;
		}
		++$items;
		if ( is_array( $value ) ) {
			foreach ( $value as $child ) {
				self::collect_pieces( $child, $depth + 1, $items, $pieces );
			}
			return;
		}
		if ( ! is_string( $value ) || false === stripos( $value, '<?php' ) ) {
			return;
		}
		if ( ! preg_match_all( '/<\?php(.*?)(?:\?>|$)/is', substr( $value, 0, self::SCAN_CAP ), $found ) ) {
			return;
		}
		foreach ( $found[1] as $code ) {
			if ( count( $pieces ) >= self::MAX_PIECES ) {
				return;
			}
			$plain = str_replace( array( '\\r', '\\n', '\\t' ), ' ', $code );
			$plain = (string) preg_replace( '/\s+/', '', str_replace( '\\', '', $plain ) );
			$pieces[ sha1( $plain ) ] = true;
		}
	}

	/**
	 * Whether a class name is on the dangerous list.
	 *
	 * @param string $name Class name.
	 * @return bool
	 */
	public static function is_dangerous_class( string $name ): bool {
		$name = strtolower( ltrim( $name, '\\' ) );
		if ( '' === $name ) {
			return false;
		}
		foreach ( self::DANGEROUS_CLASSES as $listed ) {
			$listed = strtolower( $listed );
			if ( $name === $listed ) {
				return true;
			}
			$tail = '\\' . $listed;
			if ( strlen( $name ) > strlen( $tail ) && substr( $name, -strlen( $tail ) ) === $tail ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Walks one value, collecting names into the three lists.
	 *
	 * @param mixed $value       Value to look at.
	 * @param bool  $short_field Short field switch.
	 * @param int   $depth       Current depth.
	 * @param int   $items       Items looked at so far.
	 * @param array $packed      Packed class names found.
	 * @param array $dangerous   Dangerous class names found.
	 * @param array $code        Code marker keys found.
	 */
	private static function walk( $value, bool $short_field, int $depth, int &$items, array &$packed, array &$dangerous, array &$code ): void {
		if ( $depth > self::MAX_DEPTH || $items >= self::MAX_ITEMS ) {
			return;
		}
		++$items;

		if ( is_string( $value ) ) {
			self::scan_string( $value, $short_field, $packed, $dangerous, $code );
		} elseif ( is_array( $value ) ) {
			foreach ( $value as $child ) {
				if ( $items >= self::MAX_ITEMS ) {
					return;
				}
				self::walk( $child, $short_field, $depth + 1, $items, $packed, $dangerous, $code );
			}
		} elseif ( is_object( $value ) ) {
			$class = get_class( $value );
			if ( self::is_dangerous_class( $class ) ) {
				$dangerous[ $class ] = true;
			}
		}
	}

	/**
	 * Looks at one live string.
	 *
	 * @param string $text        The string.
	 * @param bool   $short_field Short field switch.
	 * @param array  $packed      Packed class names found.
	 * @param array  $dangerous   Dangerous class names found.
	 * @param array  $code        Code marker keys found.
	 */
	private static function scan_string( string $text, bool $short_field, array &$packed, array &$dangerous, array &$code ): void {
		$text = substr( $text, 0, self::SCAN_CAP );

		if ( preg_match_all( self::PACKED_PATTERN, $text, $found ) ) {
			foreach ( $found[1] as $name ) {
				$packed[ $name ] = true;
			}
			if ( preg_match_all( self::CLASS_NAME_PATTERN, $text, $inside ) ) {
				foreach ( $inside[1] as $name ) {
					if ( self::is_dangerous_class( $name ) ) {
						$dangerous[ $name ] = true;
					}
				}
			}
		}

		foreach ( self::CODE_MARKERS as $key => $regex ) {
			if ( ! $short_field && in_array( $key, self::SHORT_ONLY, true ) ) {
				continue;
			}
			if ( preg_match( $regex, $text ) ) {
				$code[ $key ] = true;
			}
		}
	}

	/**
	 * Builds the ordered hit list: packed, dangerous_class, then code in table order.
	 *
	 * @param array $packed    Packed class names (keys).
	 * @param array $dangerous Dangerous class names (keys).
	 * @param array $code      Code marker keys (keys).
	 * @return array<int, array{kind:string,name:string}>
	 */
	private static function build( array $packed, array $dangerous, array $code ): array {
		$hits = array();
		foreach ( array_keys( $packed ) as $name ) {
			$hits[] = array( 'kind' => 'packed', 'name' => (string) $name );
		}
		foreach ( array_keys( $dangerous ) as $name ) {
			$hits[] = array( 'kind' => 'dangerous_class', 'name' => (string) $name );
		}
		foreach ( array_keys( self::CODE_MARKERS ) as $key ) {
			if ( isset( $code[ $key ] ) ) {
				$hits[] = array( 'kind' => 'code', 'name' => $key );
			}
		}
		return $hits;
	}
}
