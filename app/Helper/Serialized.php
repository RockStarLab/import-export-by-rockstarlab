<?php
/**
 * Unserialize values that come from import files or another site without creating objects.
 *
 * A meta value such as O:8:"Some_Cls":0:{} in a CSV cell must never become a PHP object
 * (PHP object injection). Arrays and scalars are restored as before; anything holding an
 * object is kept as the original text.
 *
 * @package RockStarLab\ImportExport
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

class Serialized {

	/**
	 * Drop-in for maybe_unserialize() on untrusted input.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	public static function maybe( $value ) {
		if ( ! is_string( $value ) || ! is_serialized( $value ) ) {
			return $value;
		}
		$result = self::parse( $value );
		return false === $result && 'b:0;' !== trim( $value ) ? $value : $result;
	}

	/**
	 * Drop-in for @unserialize() on untrusted input: false when the text is not a
	 * serialized array or scalar.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	public static function parse( $value ) {
		if ( ! is_string( $value ) ) {
			return false;
		}
		$result = @unserialize( trim( $value ), [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Objects are disabled.
		return self::has_object( $result ) ? false : $result;
	}

	/**
	 * Replace a string inside a database value and keep serialized data valid.
	 *
	 * Serialized values are walked as text: string lengths are recalculated, objects are
	 * rewritten without unserialize() (no class is loaded, no __wakeup/__destruct runs),
	 * class names and array keys stay as they are, a serialized value inside a string is
	 * handled the same way, and JSON with escaped slashes (http:\/\/old.test) is replaced too.
	 * A value that looks serialized but cannot be read, a custom-serialized object (C:) and
	 * an encrypted secret of this plugin are left untouched and reported in $skipped.
	 *
	 * @param string $value          Value from the database.
	 * @param string $from           Text to find (not empty).
	 * @param string $to             Replacement.
	 * @param bool   $case_sensitive Match case (ASCII letters only when false).
	 * @param int    $count          Number of replacements made, added to.
	 * @param string $skipped        Set to the reason when (a part of) the value was left as is.
	 * @return string
	 */
	public static function replace( $value, $from, $to, $case_sensitive = true, &$count = 0, &$skipped = '' ) {
		$from = (string) $from;
		if ( ! is_string( $value ) || '' === $from ) {
			return $value;
		}
		$plan = [ [ $from, (string) $to ] ];
		if ( false !== strpos( $from, '/' ) ) {
			// JSON stores "/" as "\/": replace that spelling first, then the plain one.
			array_unshift( $plan, [ str_replace( '/', '\\/', $from ), str_replace( '/', '\\/', (string) $to ) ] );
		}
		return self::replace_text( $value, $plan, (bool) $case_sensitive, $count, $skipped, 0 );
	}

	/**
	 * Whether a value contains the text to find.
	 *
	 * @param string $value          Value.
	 * @param array  $plan           Pairs [ from, to ].
	 * @param bool   $case_sensitive Match case.
	 * @return bool
	 */
	private static function contains( $value, array $plan, $case_sensitive ) {
		foreach ( $plan as $pair ) {
			if ( false !== ( $case_sensitive ? strpos( $value, $pair[0] ) : stripos( $value, $pair[0] ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Replace in one string: serialized, JSON or plain text.
	 *
	 * @param string $value          Value.
	 * @param array  $plan           Pairs [ from, to ].
	 * @param bool   $case_sensitive Match case.
	 * @param int    $count          Replacements, added to.
	 * @param string $skipped        Reason a part was left as is.
	 * @param int    $depth          Nesting of serialized values.
	 * @return string
	 */
	private static function replace_text( $value, array $plan, $case_sensitive, &$count, &$skipped, $depth ) {
		if ( ! self::contains( $value, $plan, $case_sensitive ) ) {
			return $value;
		}
		// Encrypted secret of this plugin (Secret_Box): never rewrite ciphertext.
		if ( preg_match( '#^(?:s1|o1|p0):[A-Za-z0-9+/]+={0,2}$#D', $value ) ) {
			$skipped = 'encrypted';
			return $value;
		}
		// is_serialized() does not know custom-serialized objects (C:...), so check them here too:
		// otherwise their payload would be replaced as plain text and its length would be wrong.
		if ( is_serialized( $value ) || preg_match( '/^\s*C:\d+:"[^"]*":\d+:\{/', $value ) ) {
			$lead = strlen( $value ) - strlen( ltrim( $value ) );
			$pos  = $lead;
			try {
				$node = self::parse_node( $value, $pos, 0 );
			} catch ( \UnexpectedValueException $e ) {
				$skipped = 'C' === $e->getMessage() ? 'custom_object' : 'broken_serialized';
				return $value;
			}
			if ( '' !== trim( substr( $value, $pos ) ) ) {
				$skipped = 'broken_serialized';
				return $value;
			}
			$local  = 0;
			$built  = self::build_node( $node, $plan, $case_sensitive, $local, $skipped, $depth );
			$count += $local;
			return $local ? substr( $value, 0, $lead ) . $built . substr( $value, $pos ) : $value;
		}
		foreach ( $plan as $pair ) {
			$n      = 0;
			$value  = $case_sensitive ? str_replace( $pair[0], $pair[1], $value, $n ) : str_ireplace( $pair[0], $pair[1], $value, $n );
			$count += $n;
		}
		return $value;
	}

	/**
	 * Read one serialized value as a tree, without unserialize().
	 *
	 * Node shapes: [ 'raw', text ] (scalars, references, enums, keys), [ 's', bytes ],
	 * [ 'list', head, [ [ key, value ], ... ] ] for arrays and objects (head is "a:2:{"
	 * or 'O:3:"Foo":2:{'). A custom-serialized object (C:) is opaque and stops the walk.
	 *
	 * @param string $s     Text.
	 * @param int    $pos   Offset, moved past the value.
	 * @param int    $depth Nesting.
	 * @return array
	 * @throws \UnexpectedValueException When the text is not valid serialized data.
	 */
	private static function parse_node( $s, &$pos, $depth ) {
		if ( $depth > 64 ) {
			throw new \UnexpectedValueException( 'depth' );
		}
		$type = substr( $s, $pos, 1 );
		$m    = [];
		switch ( $type ) {
			case 'N':
				if ( 'N;' !== substr( $s, $pos, 2 ) ) {
					break;
				}
				$pos += 2;
				return [ 'raw', 'N;' ];
			case 'b':
			case 'i':
			case 'd':
			case 'r':
			case 'R':
				$patterns = [
					'b' => '/\Gb:[01];/',
					'i' => '/\Gi:[+-]?\d+;/',
					'd' => '/\Gd:(?:[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?|INF|-INF|NAN);/',
					'r' => '/\Gr:\d+;/',
					'R' => '/\GR:\d+;/',
				];
				if ( ! preg_match( $patterns[ $type ], $s, $m, 0, $pos ) ) {
					break;
				}
				$pos += strlen( $m[0] );
				return [ 'raw', $m[0] ];
			case 's':
			case 'E':
				if ( ! preg_match( '/\G' . $type . ':(\d+):"/', $s, $m, 0, $pos ) ) {
					break;
				}
				$len   = (int) $m[1];
				$start = $pos + strlen( $m[0] );
				if ( '";' !== substr( $s, $start + $len, 2 ) || $start + $len > strlen( $s ) ) {
					break;
				}
				$bytes = substr( $s, $start, $len );
				$text  = substr( $s, $pos, $start + $len + 2 - $pos );
				$pos   = $start + $len + 2;
				return 's' === $type ? [ 's', $bytes, $text ] : [ 'raw', $text ];
			case 'a':
			case 'O':
				$pattern = 'a' === $type ? '/\Ga:(\d+):\{/' : '/\GO:(\d+):"([^"]*)":(\d+):\{/';
				if ( ! preg_match( $pattern, $s, $m, 0, $pos ) ) {
					break;
				}
				if ( 'O' === $type && strlen( $m[2] ) !== (int) $m[1] ) {
					break;
				}
				$items = 'a' === $type ? (int) $m[1] : (int) $m[3];
				$head  = $m[0];
				$pos  += strlen( $m[0] );
				$pairs = [];
				for ( $i = 0; $i < $items; $i++ ) {
					$key = self::parse_node( $s, $pos, $depth + 1 );
					if ( 'raw' === $key[0] && ! preg_match( '/^i:/', $key[1] ) ) {
						throw new \UnexpectedValueException( 'key' );
					}
					$pairs[] = [ 's' === $key[0] ? [ 'raw', $key[2] ] : $key, self::parse_node( $s, $pos, $depth + 1 ) ];
				}
				if ( '}' !== substr( $s, $pos, 1 ) ) {
					break;
				}
				++$pos;
				return [ 'list', $head, $pairs ];
			case 'C':
				throw new \UnexpectedValueException( 'C' );
		}
		throw new \UnexpectedValueException( 'syntax' );
	}

	/**
	 * Write a tree back, replacing inside string values and recalculating their lengths.
	 *
	 * @param array  $node           Node from parse_node().
	 * @param array  $plan           Pairs [ from, to ].
	 * @param bool   $case_sensitive Match case.
	 * @param int    $count          Replacements, added to.
	 * @param string $skipped        Reason a part was left as is.
	 * @param int    $depth          Nesting of serialized values.
	 * @return string
	 */
	private static function build_node( array $node, array $plan, $case_sensitive, &$count, &$skipped, $depth ) {
		if ( 'raw' === $node[0] ) {
			return $node[1];
		}
		if ( 's' === $node[0] ) {
			$before = $count;
			// A string can hold another serialized value or JSON: same rules, one level deeper.
			$bytes = $depth < 8 ? self::replace_text( $node[1], $plan, $case_sensitive, $count, $skipped, $depth + 1 ) : $node[1];
			return $count === $before ? $node[2] : 's:' . strlen( $bytes ) . ':"' . $bytes . '";';
		}
		$out = $node[1];
		foreach ( $node[2] as $pair ) {
			$out .= self::build_node( $pair[0], $plan, $case_sensitive, $count, $skipped, $depth ) . self::build_node( $pair[1], $plan, $case_sensitive, $count, $skipped, $depth );
		}
		return $out . '}';
	}

	/**
	 * Whether a value holds an object anywhere.
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Depth.
	 * @return bool
	 */
	private static function has_object( $value, $depth = 0 ) {
		if ( is_object( $value ) ) {
			return true;
		}
		if ( is_array( $value ) ) {
			if ( $depth > 64 ) {
				return true;
			}
			foreach ( $value as $item ) {
				if ( self::has_object( $item, $depth + 1 ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
