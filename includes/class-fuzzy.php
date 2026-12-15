<?php
/**
 * Fuzzy matching: lets a translation follow a sentence after its source is edited.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Fuzzy {

	/**
	 * Similarity 0..100 between two placeholder strings, on words (robust to small edits).
	 */
	public static function similarity( $a, $b ) {
		$a = self::tokens( $a );
		$b = self::tokens( $b );
		if ( ! $a || ! $b ) {
			return 0;
		}
		// Word-level edit distance (Levenshtein on word arrays).
		$n = count( $a );
		$m = count( $b );
		if ( $n > 400 || $m > 400 ) {
			// Very long blocks: bag-of-words overlap is good enough and O(n).
			$ca     = array_count_values( $a );
			$cb     = array_count_values( $b );
			$common = 0;
			foreach ( $ca as $w => $c ) {
				if ( isset( $cb[ $w ] ) ) {
					$common += min( $c, $cb[ $w ] );
				}
			}
			return (int) round( 200 * $common / ( $n + $m ) );
		}
		$prev = range( 0, $m );
		for ( $i = 1; $i <= $n; $i++ ) {
			$cur = array( $i );
			for ( $j = 1; $j <= $m; $j++ ) {
				$cost      = $a[ $i - 1 ] === $b[ $j - 1 ] ? 0 : 1;
				$cur[ $j ] = min( $prev[ $j ] + 1, $cur[ $j - 1 ] + 1, $prev[ $j - 1 ] + $cost );
			}
			$prev = $cur;
		}
		$dist = $prev[ $m ];
		return (int) round( 100 * ( 1 - $dist / max( $n, $m ) ) );
	}

	private static function tokens( $s ) {
		$s = preg_replace( '/<\/?\d+\/?>/', ' ', (string) $s );
		$s = function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
		preg_match_all( '/[\p{L}\p{N}]+|[^\s\p{L}\p{N}]/u', $s, $m );
		return $m[0];
	}

	/**
	 * Best candidate above threshold.
	 *
	 * @param string $source     New source.
	 * @param array  $candidates id => source.
	 * @param int    $threshold  0..100.
	 * @return array|null [id, score]
	 */
	public static function best( $source, array $candidates, $threshold ) {
		$best = null;
		$len  = strlen( $source );
		foreach ( $candidates as $id => $cand ) {
			$cl = strlen( $cand );
			// Cheap length filter: wildly different lengths cannot be similar enough.
			if ( $cl < $len * 0.4 || $cl > $len * 2.5 ) {
				continue;
			}
			$score = self::similarity( $source, $cand );
			if ( $score >= $threshold && ( ! $best || $score > $best[1] ) ) {
				$best = array( $id, $score );
			}
		}
		return $best;
	}

	/**
	 * Pair removed sources with added sources (an edit), greedy by best score.
	 *
	 * @param array $removed id/hash => source.
	 * @param array $added   id/hash => source.
	 * @return array list of [added_key, removed_key, score]
	 */
	public static function pair( array $removed, array $added, $threshold ) {
		$scores = array();
		if ( count( $removed ) * count( $added ) > 40000 ) {
			return array(); // Pathological: skip rather than hang.
		}
		foreach ( $added as $ak => $as ) {
			foreach ( $removed as $rk => $rs ) {
				$al = strlen( $as );
				$rl = strlen( $rs );
				if ( $rl < $al * 0.4 || $rl > $al * 2.5 ) {
					continue;
				}
				$sc = self::similarity( $as, $rs );
				if ( $sc >= $threshold ) {
					$scores[] = array( $ak, $rk, $sc );
				}
			}
		}
		usort(
			$scores,
			static function ( $x, $y ) {
				return $y[2] - $x[2];
			}
		);
		$used_a = array();
		$used_r = array();
		$out    = array();
		foreach ( $scores as $s ) {
			if ( isset( $used_a[ $s[0] ] ) || isset( $used_r[ $s[1] ] ) ) {
				continue;
			}
			$used_a[ $s[0] ] = true;
			$used_r[ $s[1] ] = true;
			$out[]           = $s;
		}
		return $out;
	}
}
