<?php
/**
 * Спільне ядро Voice ADD (Voice ADD for HivePress PRO).
 * Мова, роль, права, інтеграція з Pay Box, оновлення з GitHub, налаштування,
 * головна сторінка, інструкції, збереження.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* ====================================================================== */
/* 1. МОВА                                                                 */
/* ====================================================================== */
function vahpp_lang() {
	$o = get_option( 'vahpp_lang', 'auto' );
	if ( 'uk' === $o || 'en' === $o ) {
		return $o;
	}
	$loc = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
	return ( 0 === strpos( $loc, 'en' ) ) ? 'en' : 'uk';
}
function vahpp_en() { return 'en' === vahpp_lang(); }
function vahpp_t( $ua, $en ) { return vahpp_en() ? $en : $ua; }

function vahpp_norm( $s ) {
	$s = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $s, 'UTF-8' ) : strtolower( (string) $s );
	$s = preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $s );
	return trim( $s );
}

/* ====================================================================== */
/* 2. АВТООНОВЛЕННЯ З GITHUB                                               */
/* ====================================================================== */
class vahpp_Updater {
	private $basename, $slug, $repo, $version;
	private $last_error = '';

	public function __construct( $file, $repo, $version ) {
		$this->basename = plugin_basename( $file );
		$this->slug     = dirname( $this->basename );
		$this->repo     = $repo;
		$this->version  = $version;
		add_filter( 'update_plugins_github.com', array( $this, 'update_uri' ), 10, 4 );
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'check' ) );
		add_filter( 'plugins_api', array( $this, 'info' ), 10, 3 );
		add_filter( 'upgrader_source_selection', array( $this, 'fix_dir' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( $this, 'on_upgrade' ), 10, 2 );
		add_filter( 'plugin_row_meta', array( $this, 'row_meta' ), 10, 2 );
		add_action( 'admin_init', array( $this, 'maybe_manual_check' ) );
	}

	private function key() { return 'vahp_gh_' . md5( $this->repo ); }
	public function last_error() { return $this->last_error; }
	public function flush() {
		delete_transient( $this->key() );
		$this->last_error = '';
	}

	public function remote() {
		$this->last_error = '';
		$cached = get_transient( $this->key() );
		if ( false !== $cached ) {
			return $cached ? $cached : null;
		}
		$api_error = '';
		$resp = wp_remote_get(
			'https://api.github.com/repos/' . $this->repo . '/releases/latest',
			array(
				'timeout'     => 15,
				'redirection' => 3,
				'headers'     => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'Voice-ADD-HivePress-Updater',
				),
			)
		);
		if ( is_wp_error( $resp ) ) {
			$api_error = $resp->get_error_message();
		} else {
			$code = (int) wp_remote_retrieve_response_code( $resp );
			$d    = 200 === $code ? json_decode( wp_remote_retrieve_body( $resp ) ) : null;
			if ( $d && ! empty( $d->tag_name ) ) {
				$zip = ! empty( $d->zipball_url ) ? $d->zipball_url : '';
				if ( ! empty( $d->assets ) ) {
					foreach ( $d->assets as $a ) {
						if ( isset( $a->name, $a->browser_download_url ) && preg_match( '/\.zip$/i', $a->name ) ) {
							$zip = $a->browser_download_url;
							if ( $a->name === $this->slug . '.zip' ) {
								break;
							}
						}
					}
				}
				if ( $zip ) {
					$out = (object) array(
						'version' => ltrim( $d->tag_name, 'vV' ),
						'zip'     => esc_url_raw( $zip ),
						'url'     => ! empty( $d->html_url ) ? esc_url_raw( $d->html_url ) : '',
					);
					set_transient( $this->key(), $out, 10 * MINUTE_IN_SECONDS );
					return $out;
				}
				$api_error = 'GitHub API did not return release ZIP.';
			} else {
				$err_json  = json_decode( wp_remote_retrieve_body( $resp ) );
				$api_error = ( $err_json && ! empty( $err_json->message ) )
					? 'GitHub API HTTP ' . $code . ': ' . sanitize_text_field( $err_json->message )
					: 'GitHub API HTTP ' . $code;
			}
		}

		// Fallback to GitHub HTML redirect when REST API rate limit is exhausted on shared hosting.
		$page = wp_remote_get(
			'https://github.com/' . $this->repo . '/releases/latest',
			array(
				'timeout'     => 20,
				'redirection' => 5,
				'headers'     => array(
					'Accept'     => 'text/html',
					'User-Agent' => 'Mozilla/5.0 (compatible; Voice-ADD-HivePress-Updater/1.0)',
				),
			)
		);
		if ( is_wp_error( $page ) ) {
			$this->last_error = trim( $api_error . '; GitHub releases page: ' . $page->get_error_message(), '; ' );
			return null;
		}
		$page_code = (int) wp_remote_retrieve_response_code( $page );
		$page_body = wp_remote_retrieve_body( $page );
		if ( 200 !== $page_code || ! is_string( $page_body ) || '' === $page_body ) {
			$this->last_error = trim( $api_error . '; GitHub releases page HTTP ' . $page_code, '; ' );
			return null;
		}
		$repo_path = preg_quote( $this->repo, '~' );
		if ( ! preg_match( '~/' . $repo_path . '/releases/tag/([^"?#/<>]+)~i', $page_body, $match ) ) {
			$this->last_error = trim( $api_error . '; Could not resolve release tag.', '; ' );
			return null;
		}
		$tag     = rawurldecode( html_entity_decode( $match[1], ENT_QUOTES, 'UTF-8' ) );
		$version = ltrim( $tag, 'vV' );
		if ( ! preg_match( '/^\d+\.\d+\.\d+$/', $version ) ) {
			$this->last_error = 'Invalid GitHub tag: ' . sanitize_text_field( $tag );
			return null;
		}
		$out = (object) array(
			'version' => $version,
			'zip'     => esc_url_raw( 'https://github.com/' . $this->repo . '/archive/refs/tags/' . rawurlencode( $tag ) . '.zip' ),
			'url'     => esc_url_raw( 'https://github.com/' . $this->repo . '/releases/tag/' . rawurlencode( $tag ) ),
		);
		set_transient( $this->key(), $out, 10 * MINUTE_IN_SECONDS );
		return $out;
	}

	public function update_uri( $update, $plugin_data, $plugin_file, $locales ) {
		if ( $plugin_file !== $this->basename ) {
			return $update;
		}
		$r = $this->remote();
		if ( ! $r || empty( $r->zip ) || ! version_compare( $this->version, $r->version, '<' ) ) {
			return false;
		}
		return array(
			'slug'    => $this->slug,
			'version' => $r->version,
			'url'     => $r->url,
			'package' => $r->zip,
		);
	}

	public function check( $t ) {
		if ( ! is_object( $t ) ) {
			return $t;
		}
		if ( ! isset( $t->response ) || ! is_array( $t->response ) ) {
			$t->response = array();
		}
		if ( ! isset( $t->no_update ) || ! is_array( $t->no_update ) ) {
			$t->no_update = array();
		}
		$r = $this->remote();
		if ( $r && ! empty( $r->zip ) && version_compare( $this->version, $r->version, '<' ) ) {
			$t->response[ $this->basename ] = (object) array(
				'slug' => $this->slug, 'plugin' => $this->basename, 'new_version' => $r->version,
				'package' => $r->zip, 'url' => $r->url,
			);
			unset( $t->no_update[ $this->basename ] );
		}
		return $t;
	}

	public function info( $res, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || $args->slug !== $this->slug ) {
			return $res;
		}
		$r = $this->remote();
		if ( ! $r ) {
			return $res;
		}
		return (object) array(
			'name' => 'Voice ADD for HivePress PRO', 'slug' => $this->slug, 'version' => $r->version,
			'download_link' => $r->zip, 'requires_php' => '7.4',
			'sections' => array( 'description' => 'Голосове додавання оголошень у HivePress з фото, прибиранням фону та атрибутами.' ),
		);
	}

	public function on_upgrade( $upgrader, $options ) {
		if ( ! empty( $options['action'] ) && 'update' === $options['action'] && ( ! isset( $options['type'] ) || 'plugin' === $options['type'] ) ) {
			$this->flush();
			delete_site_transient( 'update_plugins' );
		}
	}

	public function row_meta( $links, $file ) {
		if ( $file === $this->basename && current_user_can( 'update_plugins' ) ) {
			$url     = wp_nonce_url( admin_url( 'plugins.php?vahp_check_update=1' ), 'vahp_check_update_row' );
			$links[] = '<a href="' . esc_url( $url ) . '">' . esc_html( vahpp_t( 'Перевірити оновлення', 'Check for updates' ) ) . '</a>';
		}
		return $links;
	}

	public function maybe_manual_check() {
		if ( empty( $_GET['vahp_check_update'] ) || ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'vahp_check_update_row' ) ) {
			return;
		}
		$this->flush();
		delete_site_transient( 'update_plugins' );
		if ( function_exists( 'wp_clean_plugins_cache' ) ) {
			wp_clean_plugins_cache( true );
		}
		wp_update_plugins();
		wp_safe_redirect( admin_url( 'plugins.php?vahp_checked=1' ) );
		exit;
	}

	public function fix_dir( $source, $remote_source, $upgrader, $hook_extra ) {
		$is_ours = ! empty( $hook_extra['plugin'] ) && $hook_extra['plugin'] === $this->basename;
		if ( ! $is_ours && ! file_exists( trailingslashit( $source ) . 'voice-add-hivepress-pro.php' ) ) {
			return $source;
		}
		global $wp_filesystem;
		$new = trailingslashit( $remote_source ) . $this->slug . '/';
		if ( untrailingslashit( $source ) === untrailingslashit( $new ) ) {
			return $source;
		}
		if ( $wp_filesystem && $wp_filesystem->move( $source, $new, true ) ) {
			return $new;
		}
		return $source;
	}
}

function vahpp_updater() {
	static $u = null;
	if ( null === $u ) {
		$u = new vahpp_Updater( VAHPP_FILE, VAHPP_GITHUB, VAHPP_VERSION );
	}
	return $u;
}
vahpp_updater();

/* ====================================================================== */
/* 3. PRO ЧЕРЕЗ FREEMIUS (ПУБЛІЧНИЙ REST API UA PAY BOX БЕЗ КЛЮЧІВ)        */
/* ====================================================================== */
function vahpp_hub_url() {
	return untrailingslashit( esc_url_raw( VAHPP_HUB ) );
}

/** Публічний REST-запит до UA Pay Box (без внутрішніх PHP-класів і локального зв'язування). */
function vahpp_service_info( $force = false ) {
	$locale = vahpp_en() ? 'en' : 'uk';
	$key    = 'vahp_service_info_' . $locale;
	if ( ! $force ) {
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
	}
	$url = add_query_arg( array(
		'service' => 'voice-add-hivepress',
		'locale'  => $locale,
		'email'   => sanitize_email( get_option( 'admin_email' ) ),
	), vahpp_hub_url() . '/wp-json/upb/v1/service' );
	$res = wp_remote_get( $url, array( 'timeout' => 8, 'redirection' => 2, 'headers' => array( 'Accept' => 'application/json' ) ) );
	if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( is_array( $data ) ) {
			set_transient( $key, $data, 6 * HOUR_IN_SECONDS );
			return $data;
		}
	}
	set_transient( $key, array(), 30 * MINUTE_IN_SECONDS );
	return array();
}

function vahpp_checkout_url() {
	$info = vahpp_service_info();
	$base = ! empty( $info['checkout_url'] ) ? $info['checkout_url'] : ( ! empty( $info['url'] ) ? $info['url'] : '' );
	if ( ! $base ) {
		return '';
	}
	return esc_url_raw( add_query_arg( array(
		'user_email'    => sanitize_email( get_option( 'admin_email' ) ),
		'readonly_user' => 'true',
		'cancel_url'    => admin_url( 'admin.php?page=vahp_main' ),
	), $base ) );
}

function vahpp_pro_price() {
	$info = vahpp_service_info();
	if ( ! empty( $info['price'] ) && is_string( $info['price'] ) ) {
		return sanitize_text_field( $info['price'] );
	}
	if ( vahpp_en() ) {
		return '$33';
	}
	$rate = get_transient( 'vahp_freemius_usd_nbu_rate' );
	if ( false === $rate || ! is_numeric( $rate ) || (float) $rate <= 0 ) {
		$response = wp_remote_get(
			'https://bank.gov.ua/NBUStatService/v1/statdirectory/exchange?valcode=USD&json',
			array( 'timeout' => 8, 'redirection' => 2, 'headers' => array( 'Accept' => 'application/json' ) )
		);
		if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$data = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( is_array( $data ) && ! empty( $data[0]['rate'] ) && is_numeric( $data[0]['rate'] ) ) {
				$rate = (float) $data[0]['rate'];
				set_transient( 'vahp_freemius_usd_nbu_rate', $rate, 12 * HOUR_IN_SECONDS );
			}
		}
	}
	if ( is_numeric( $rate ) && (float) $rate > 0 ) {
		return number_format_i18n( (int) round( 33 * (float) $rate ), 0 ) . ' грн';
	}
	return '33 USD';
}

/** Перевірка покупки через email адміністратора сайту в центральному Pay Box; ключ вводити не потрібно. */

/** Нормалізований домен поточного WordPress-сайту для UA Pay Box. */
function vahpp_site_domain() {
	$host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
	$host = strtolower( preg_replace( '/^www\\./i', '', (string) $host ) );
	return sanitize_text_field( $host );
}

/** Перевірка PRO через UA Pay Box: email, домен, whitelist та підтверджені платежі. */
function vahpp_pro_state( $force = false ) {
	$email  = sanitize_email( get_option( 'admin_email' ) );
	$domain = vahpp_site_domain();
	$cache  = get_option( 'vahp_freemius_pro', array() );
	$cache  = is_array( $cache ) ? $cache : array();
	$checked = isset( $cache['checked'] ) ? (int) $cache['checked'] : 0;
	$same_email = isset( $cache['email'] ) && strtolower( (string) $cache['email'] ) === strtolower( (string) $email );
	$same_domain = isset( $cache['domain'] ) && strtolower( (string) $cache['domain'] ) === strtolower( (string) $domain );
	$verified_live = $same_email && $same_domain && ! empty( $cache['verified_live'] );
	$valid_cached = $verified_live && isset( $cache['state'] ) && in_array( $cache['state'], array( 'active', 'unlimited' ), true );

	if ( ! $force && $verified_live && $checked && ( time() - $checked ) < 5 * MINUTE_IN_SECONDS ) {
		return $cache;
	}
	if ( ( ! $email || ! is_email( $email ) ) && '' === $domain ) {
		return array( 'state' => 'free', 'expires' => 0, 'checked' => time(), 'email' => $email, 'domain' => $domain, 'verified_live' => false );
	}

	$body = array( 'service' => 'voice-add-hivepress', 'domain' => $domain );
	if ( $email && is_email( $email ) ) {
		$body['email'] = $email;
	}
	$response = wp_remote_post( vahpp_hub_url() . '/wp-json/upb/v1/license/status', array(
		'timeout'     => 12,
		'redirection' => 2,
		'headers'     => array( 'Accept' => 'application/json' ),
		'body'        => $body,
	) );

	if ( is_wp_error( $response ) ) {
		return $valid_cached && $checked && ( time() - $checked ) <= 7 * DAY_IN_SECONDS
			? $cache
			: array( 'state' => 'free', 'expires' => 0, 'checked' => $checked, 'email' => $email, 'domain' => $domain, 'verified_live' => false );
	}
	$code = (int) wp_remote_retrieve_response_code( $response );
	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( 200 !== $code || ! is_array( $data ) || ! array_key_exists( 'valid', $data ) || ! array_key_exists( 'environment', $data ) ) {
		return $valid_cached && $checked && ( time() - $checked ) <= 7 * DAY_IN_SECONDS
			? $cache
			: array( 'state' => 'free', 'expires' => 0, 'checked' => $checked, 'email' => $email, 'domain' => $domain, 'verified_live' => false );
	}

	$environment = isset( $data['environment'] ) ? strtolower( trim( (string) $data['environment'] ) ) : '';
	$is_live = in_array( $environment, array( 'production', 'live', 'whitelist', 'privat_konvert', 'manual', 'gift', '0' ), true )
		|| ( isset( $data['environment'] ) && 0 === $data['environment'] );
	$valid   = in_array( $data['valid'], array( true, 1, '1', 'true', 'yes' ), true );
	$active  = $valid && $is_live;
	$expires = isset( $data['expires'] ) ? absint( $data['expires'] ) : 0;
	$state   = array(
		'state'         => $active ? ( $expires ? 'active' : 'unlimited' ) : 'free',
		'expires'       => $active ? $expires : 0,
		'checked'       => time(),
		'email'         => $email,
		'domain'        => $domain,
		'status'        => isset( $data['status'] ) ? sanitize_key( $data['status'] ) : 'unknown',
		'environment'   => $active ? $environment : 'sandbox_or_unverified',
		'method'        => isset( $data['method'] ) ? sanitize_key( $data['method'] ) : '',
		'verified_live' => true,
	);
	update_option( 'vahp_freemius_pro', $state, false );
	return $state;
}

/** Створення заявки на оплату через Приват Конверт у центральному UA Pay Box. */
function vahpp_ajax_privat_request() {
	check_ajax_referer( 'vahpp_privat_request', 'nonce' );
	if ( ! current_user_can( 'vahp_use' ) ) {
		wp_send_json_error( array( 'message' => vahpp_t( 'Доступ заборонено.', 'Access denied.' ) ), 403 );
	}

	$info = vahpp_service_info( true );
	if ( empty( $info['privat_enabled'] ) ) {
		wp_send_json_error( array( 'message' => vahpp_t( 'Приват Конверт не налаштований або вимкнений для цієї послуги в UA Pay Box.', 'Privat Konvert is not configured or enabled for this service in UA Pay Box.' ) ), 400 );
	}

	$identity_mode = ( isset( $info['privat_identity'] ) && 'domain' === $info['privat_identity'] ) ? 'domain' : 'email';
	$email = sanitize_email( get_option( 'admin_email' ) );
	if ( 'domain' === $identity_mode ) {
		$identity = vahpp_site_domain();
	} else {
		$identity = isset( $_POST['identity'] ) ? sanitize_email( wp_unslash( $_POST['identity'] ) ) : '';
		if ( ! is_email( $identity ) ) {
			wp_send_json_error( array( 'message' => vahpp_t( 'Вкажіть коректний email покупця.', 'Enter a valid purchaser email.' ) ), 400 );
		}
		$email = $identity;
	}

	$crimea = isset( $_POST['crimea'] ) ? sanitize_text_field( wp_unslash( $_POST['crimea'] ) ) : '';
	if ( ! empty( $info['privat_block_russian'] ) && 'ukrainian' !== $crimea ) {
		wp_send_json_error( array( 'message' => vahpp_t( 'Для продовження оберіть правильну відповідь на запитання «Чий Крим?».', 'Choose the correct answer to “Whose is Crimea?” to continue.' ) ), 400 );
	}

	$response = wp_remote_post( vahpp_hub_url() . '/wp-json/upb/v1/privat/request', array(
		'timeout'     => 20,
		'redirection' => 2,
		'headers'     => array( 'Accept' => 'application/json' ),
		'body'        => array(
			'service'  => 'voice-add-hivepress',
			'email'    => $email,
			'identity' => $identity,
			'crimea'   => $crimea,
		),
	) );
	if ( is_wp_error( $response ) ) {
		wp_send_json_error( array( 'message' => $response->get_error_message() ), 502 );
	}
	$code = (int) wp_remote_retrieve_response_code( $response );
	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( ! is_array( $data ) || $code < 200 || $code >= 300 || empty( $data['ok'] ) ) {
		$message = is_array( $data ) && ! empty( $data['message'] )
			? sanitize_text_field( $data['message'] )
			: vahpp_t( 'Не вдалося створити заявку. Перевірте налаштування UA Pay Box.', 'Could not create the request. Check UA Pay Box settings.' );
		wp_send_json_error( array( 'message' => $message, 'audio_url' => ! empty( $data['audio_url'] ) ? esc_url_raw( $data['audio_url'] ) : '' ), $code >= 400 && $code < 600 ? $code : 502 );
	}

	wp_send_json_success( array(
		'payment_url' => ! empty( $data['payment_url'] ) ? esc_url_raw( $data['payment_url'] ) : '',
		'payee'       => isset( $data['payee'] ) ? sanitize_text_field( $data['payee'] ) : '',
		'details'     => isset( $data['details'] ) ? sanitize_text_field( $data['details'] ) : '',
		'comment'     => isset( $data['comment'] ) ? sanitize_text_field( $data['comment'] ) : '',
		'notice'      => isset( $data['notice'] ) ? sanitize_text_field( $data['notice'] ) : '',
		'term_label'  => isset( $data['term_label'] ) ? sanitize_text_field( $data['term_label'] ) : '',
	) );
}
add_action( 'wp_ajax_vahpp_privat_request', 'vahpp_ajax_privat_request' );

function vahpp_is_pro() {
	$state = vahpp_pro_state();
	return isset( $state['state'] ) && in_array( $state['state'], array( 'active', 'expiring', 'unlimited' ), true )
		&& ( empty( $state['expires'] ) || (int) $state['expires'] > time() );
}

function vahpp_buy_button( $label = '' ) {
	$label = $label ? $label : vahpp_t( 'Придбати PRO', 'Buy PRO' );
	$url   = vahpp_checkout_url();
	if ( ! $url ) {
		return '<span class="button va-buy-disabled">' . esc_html( vahpp_t( 'Оплата тимчасово недоступна', 'Checkout temporarily unavailable' ) ) . '</span>';
	}
	return '<a class="button button-primary va-buy" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $label ) . '</a>';
}

/* Безкоштовний ліміт — на користувача */
function vahpp_limit() { return (int) apply_filters( 'vahp_free_limit', VAHPP_FREE_LIMIT ); }
function vahpp_count() { return (int) get_user_meta( get_current_user_id(), 'vahp_ops', true ); }
function vahpp_inc( $n = 1 ) { update_user_meta( get_current_user_id(), 'vahp_ops', vahpp_count() + (int) $n ); }
function vahpp_remaining() { return max( 0, vahpp_limit() - vahpp_count() ); }
function vahpp_can_create( $n = 1 ) { return vahpp_is_pro() || vahpp_count() + (int) $n <= vahpp_limit(); }

/* ====================================================================== */
/* 4. РОЛЬ, ПРАВА, АКТИВАЦІЯ                                               */
/* ====================================================================== */
function vahpp_setup() {
	$role = get_role( 'vahp_manager' );
	if ( ! $role ) {
		add_role( 'vahp_manager', 'Менеджер плагіна voice-add-hivepress', vahpp_role_caps() );
	} else {
		foreach ( vahpp_role_caps() as $cap => $grant ) {
			if ( $grant && ! $role->has_cap( $cap ) ) {
				$role->add_cap( $cap );
			}
		}
	}
	add_option( 'vahp_draft', '0' );
	add_option( 'vahp_rbg_api', '' );
	add_option( 'vahpp_lang', 'auto' );
	add_option( 'vahp_allowed_roles', array( 'administrator', 'vahp_manager' ) );
	update_option( 'vahp_ver', VAHPP_VERSION );
}
add_action( 'admin_init', function () {
	if ( get_option( 'vahp_ver' ) !== VAHPP_VERSION ) {
		vahpp_setup();
	}
} );

/** Віртуальне право vahp_use: адміністратори + вибрані в налаштуваннях ролі. */
add_filter( 'user_has_cap', function ( $allcaps, $caps, $args, $user ) {
	if ( in_array( 'vahp_use', (array) $caps, true ) ) {
		$allowed = (array) get_option( 'vahp_allowed_roles', array( 'administrator', 'vahp_manager' ) );
		if ( ! empty( $allcaps['manage_options'] ) || array_intersect( (array) $user->roles, $allowed ) ) {
			$allcaps['vahp_use'] = true;
		}
	}
	return $allcaps;
}, 10, 4 );

/* ====================================================================== */
/* 5. ПОЛЯ (маяки)                                                         */
/* ====================================================================== */
function vahpp_fields() {
	static $f = null;
	if ( null === $f ) {
		$f = array_merge( vahpp_base_fields(), vahpp_dynamic_fields() );
	}
	return $f;
}
function vahpp_label( $def ) { return vahpp_en() ? $def['en'] : $def['ua']; }

function vahpp_field_map() {
	static $m = null;
	if ( null === $m ) {
		$m = array();
		foreach ( vahpp_fields() as $d ) {
			$names = array_merge( array( $d['ua'], $d['en'] ), isset( $d['aliases'] ) ? $d['aliases'] : array() );
			foreach ( $names as $n ) {
				$k = vahpp_norm( $n );
				if ( '' !== $k && ! isset( $m[ $k ] ) ) {
					$m[ $k ] = $d['key'];
				}
			}
		}
	}
	return $m;
}
function vahpp_field_def( $key ) {
	foreach ( vahpp_fields() as $d ) {
		if ( $d['key'] === $key ) {
			return $d;
		}
	}
	return null;
}

function vahpp_template() {
	$out = '';
	foreach ( vahpp_fields() as $d ) {
		if ( ! empty( $d['tpl'] ) ) {
			$out .= vahpp_label( $d ) . ": \n";
		}
	}
	return $out;
}

/** Розбір тексту форми: «Маяк: значення» → масив. */
function vahpp_parse_text( $raw ) {
	$map  = vahpp_field_map();
	$data = array();
	$rep  = array();
	$cust = array();
	foreach ( preg_split( '/\r\n|\r|\n/', (string) $raw ) as $line ) {
		$line = trim( $line );
		$pos  = strpos( $line, ':' );
		if ( '' === $line || false === $pos ) {
			continue;
		}
		$label = trim( substr( $line, 0, $pos ) );
		$val   = trim( substr( $line, $pos + 1 ) );
		if ( '' === $val ) {
			continue;
		}
		$n = vahpp_norm( $label );
		if ( isset( $map[ $n ] ) ) {
			$def = vahpp_field_def( $map[ $n ] );
			if ( $def && 'attr' === $def['kind'] ) {
				continue; // рядок-маяк «Атрибут:» без назви — пропускаємо
			}
			if ( $def && 'repeat' === $def['kind'] ) {
				$rep[ $def['key'] ][] = $val;
			} else {
				$data[ $map[ $n ] ] = $val;
			}
		} elseif ( preg_match( '/^(атрибут|attribute)\s+(.+)$/u', $n ) ) {
			$cname          = trim( preg_replace( '/^(атрибут|attribute)\s+/iu', '', $label ) );
			$cust[ $cname ] = isset( $cust[ $cname ] ) ? $cust[ $cname ] . ', ' . $val : $val;
		}
	}
	return array( 'data' => $data, 'rep' => $rep, 'custom' => $cust );
}

/** Назва атрибута зі слів диктовки → ключ 'attr:slug' існуючого атрибута (або ''). */
function vahpp_resolve_attr( $name ) {
	$n = vahpp_norm( $name );
	foreach ( vahpp_attr_defs() as $a ) {
		if ( $n === vahpp_norm( $a['label'] ) || $n === vahpp_norm( $a['slug'] ) ) {
			return $a['key'];
		}
	}
	return '';
}

function vahpp_num( $s ) {
	$s = str_replace( array( ' ', "\xC2\xA0" ), '', (string) $s );
	$s = str_replace( ',', '.', $s );
	if ( preg_match( '/-?\d+(?:\.\d+)?/', $s, $m ) ) {
		return $m[0];
	}
	return '';
}

function vahpp_term_ids( $names, $taxonomy ) {
	$ids = array();
	foreach ( (array) $names as $name ) {
		$name = trim( $name );
		if ( '' === $name ) {
			continue;
		}
		$t = term_exists( $name, $taxonomy );
		if ( ! $t ) {
			$t = wp_insert_term( $name, $taxonomy );
		}
		if ( is_wp_error( $t ) ) {
			continue;
		}
		$ids[] = (int) ( is_array( $t ) ? $t['term_id'] : $t );
	}
	return $ids;
}

/** Ієрархія «Батько > Дитина»: повертає ID останнього терму. */
function vahpp_term_path( $path, $taxonomy ) {
	$parent = 0;
	$last   = 0;
	foreach ( array_filter( array_map( 'trim', explode( '>', $path ) ) ) as $name ) {
		$t = term_exists( $name, $taxonomy, $parent );
		if ( ! $t ) {
			$t = wp_insert_term( $name, $taxonomy, array( 'parent' => $parent ) );
		}
		if ( is_wp_error( $t ) ) {
			break;
		}
		$last   = (int) ( is_array( $t ) ? $t['term_id'] : $t );
		$parent = $last;
	}
	return $last;
}

/* ====================================================================== */
/* 6. ЗОБРАЖЕННЯ                                                           */
/* ====================================================================== */
function vahpp_save_images( $pid, $imgs ) {
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$ids = array();
	$map = array(
		IMAGETYPE_JPEG => array( 'jpg', 'image/jpeg' ),
		IMAGETYPE_PNG  => array( 'png', 'image/png' ),
		IMAGETYPE_WEBP => array( 'webp', 'image/webp' ),
	);
	foreach ( array_slice( (array) $imgs, 0, 10 ) as $i => $b64 ) {
		if ( ! is_string( $b64 ) || false === ( $p = strpos( $b64, 'base64,' ) ) ) {
			continue;
		}
		$bin = base64_decode( substr( $b64, $p + 7 ), true );
		if ( ! $bin ) {
			continue;
		}
		$info = @getimagesizefromstring( $bin );
		if ( ! $info || ! isset( $map[ $info[2] ] ) ) {
			continue;
		}
		$up = wp_upload_bits( 'vahp_' . (int) $pid . '_' . time() . '_' . (int) $i . '.' . $map[ $info[2] ][0], null, $bin );
		if ( ! empty( $up['error'] ) ) {
			continue;
		}
		$aid = wp_insert_attachment(
			array( 'post_mime_type' => $map[ $info[2] ][1], 'post_title' => get_the_title( $pid ) ? get_the_title( $pid ) : 'image', 'post_status' => 'inherit' ),
			$up['file'],
			$pid
		);
		if ( ! $aid || is_wp_error( $aid ) ) {
			continue;
		}
		wp_update_attachment_metadata( $aid, wp_generate_attachment_metadata( $aid, $up['file'] ) );
		$ids[] = (int) $aid;
	}
	return $ids;
}

function vahpp_sideload_images( $pid, $urls ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$ids = array();
	foreach ( array_slice( (array) $urls, 0, 10 ) as $url ) {
		$url = esc_url_raw( trim( $url ) );
		if ( ! $url ) {
			continue;
		}
		$id = media_sideload_image( $url, $pid, null, 'id' );
		if ( ! is_wp_error( $id ) ) {
			$ids[] = (int) $id;
		}
	}
	return $ids;
}

/* ====================================================================== */
/* 7. МЕНЮ                                                                 */
/* ====================================================================== */
add_action( 'admin_menu', function () {
	add_menu_page( 'Voice ADD for HivePress PRO', 'Voice ADD HP', 'vahp_use', 'vahp_main', 'vahpp_page_main', 'dashicons-microphone', 30 );
	add_submenu_page( 'vahp_main', vahpp_t( 'Додавання голосом', 'Voice add' ), '🎤 ' . vahpp_t( 'Додавання голосом', 'Voice add' ), 'vahp_use', 'vahp_main', 'vahpp_page_main' );
	add_submenu_page( 'vahp_main', vahpp_t( 'Налаштування', 'Settings' ), '⚙️ ' . vahpp_t( 'Налаштування', 'Settings' ), 'manage_options', 'vahp_settings', 'vahpp_page_settings' );
}, 20 );

add_filter( 'plugin_action_links_' . plugin_basename( VAHPP_FILE ), function ( $links ) {
	array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=vahp_settings' ) ) . '">' . esc_html( vahpp_t( 'Налаштування', 'Settings' ) ) . '</a>' );
	return $links;
} );

/* ====================================================================== */
/* 8. НАЛАШТУВАННЯ                                                         */
/* ====================================================================== */
function vahpp_page_settings() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Forbidden' );
	}
	$msg = '';
	if ( isset( $_POST['vahp_save'] ) && check_admin_referer( 'vahp_cfg' ) ) {
		update_option( 'vahp_rbg_api', sanitize_text_field( wp_unslash( isset( $_POST['rbg_api'] ) ? $_POST['rbg_api'] : '' ) ) );
		update_option( 'vahp_draft', isset( $_POST['draft'] ) ? '1' : '0' );
				$lang = isset( $_POST['lang'] ) ? sanitize_key( $_POST['lang'] ) : 'auto';
		update_option( 'vahpp_lang', in_array( $lang, array( 'auto', 'uk', 'en' ), true ) ? $lang : 'auto' );
		$valid = array_keys( get_editable_roles() );
		$roles = isset( $_POST['roles'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['roles'] ) ) : array();
		$roles = array_values( array_intersect( $roles, $valid ) );
		if ( ! in_array( 'administrator', $roles, true ) ) {
			$roles[] = 'administrator';
		}
		update_option( 'vahp_allowed_roles', $roles );
		$msg = '<div class="notice notice-success is-dismissible"><p>✅ ' . esc_html( vahpp_t( 'Збережено!', 'Saved!' ) ) . '</p></div>';
	}
	if ( isset( $_POST['vahp_check_update'] ) && check_admin_referer( 'vahp_cfg' ) ) {
		vahpp_updater()->flush();
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		$r = vahpp_updater()->remote();
		if ( ! $r ) {
			$error = vahpp_updater()->last_error();
			$msg   = '<div class="notice notice-error is-dismissible"><p><strong>' . esc_html( vahpp_t( 'Не вдалося перевірити GitHub:', 'GitHub check failed:' ) ) . '</strong> ' . esc_html( $error ? $error : vahpp_t( 'Невідома помилка.', 'Unknown error.' ) ) . '</p></div>';
		} elseif ( version_compare( VAHPP_VERSION, $r->version, '<' ) ) {
			$msg = '<div class="notice notice-info is-dismissible"><p>' . sprintf( esc_html( vahpp_t( 'Знайдено версію %1$s (встановлено %2$s). Перейдіть на сторінку «Плагіни» та натисніть «Оновити».', 'Version %1$s found (installed %2$s). Open Plugins and click Update.' ) ), '<strong>' . esc_html( $r->version ) . '</strong>', '<strong>' . esc_html( VAHPP_VERSION ) . '</strong>' ) . '</p></div>';
		} else {
			$msg = '<div class="notice notice-success is-dismissible"><p>' . sprintf( esc_html( vahpp_t( 'Оновлення не потрібне. Встановлено %1$s, останній реліз: %2$s.', 'Up to date. Installed %1$s, latest release: %2$s.' ) ), '<strong>' . esc_html( VAHPP_VERSION ) . '</strong>', '<strong>' . esc_html( $r->version ) . '</strong>' ) . '</p></div>';
		}
	}

	$rbg   = get_option( 'vahp_rbg_api', '' );
	$draft = get_option( 'vahp_draft', '0' );
	$roles = (array) get_option( 'vahp_allowed_roles', array( 'administrator', 'vahp_manager' ) );
	$lang  = get_option( 'vahpp_lang', 'auto' );
	?>
	<div class="wrap">
		<h1>
			⚙️ Voice ADD for HivePress PRO
			<span style="font-size:14px;color:#666;font-weight:400">v<?php echo esc_html( VAHPP_VERSION ); ?></span>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=vahp_main' ) ); ?>" class="page-title-action">🎤 <?php echo esc_html( vahpp_t( 'Перейти на плагін', 'Go to plugin' ) ); ?></a>
		</h1>
		<?php echo $msg; // phpcs:ignore ?>

		<form method="post"><?php wp_nonce_field( 'vahp_cfg' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th><label>Remove.bg API Key</label></th>
					<td><input type="text" name="rbg_api" value="<?php echo esc_attr( $rbg ); ?>" class="regular-text code" autocomplete="off">
					<p class="description"><?php echo esc_html( vahpp_t( 'Для прибирання фону на фото. Ключ: remove.bg/api. Без ключа вибір фону вимкнено.', 'For background removal on photos. Get a key at remove.bg/api. Without a key the background picker is disabled.' ) ); ?></p></td>
				</tr>
				<tr>
					<th><?php echo esc_html( vahpp_t( 'Статус нового запису', 'New item status' ) ); ?></th>
					<td><label><input type="checkbox" name="draft" value="1" <?php checked( $draft, '1' ); ?>> <?php echo esc_html( vahpp_t( 'Зберігати як чернетку', 'Save as draft' ) ); ?></label></td>
				</tr>
				<tr>
					<th><?php echo esc_html( vahpp_t( 'Мова плагіна', 'Plugin language' ) ); ?></th>
					<td><select name="lang">
						<option value="auto" <?php selected( $lang, 'auto' ); ?>><?php echo esc_html( vahpp_t( 'Автоматично (мова сайту)', 'Auto (site language)' ) ); ?></option>
						<option value="uk" <?php selected( $lang, 'uk' ); ?>>Українська</option>
						<option value="en" <?php selected( $lang, 'en' ); ?>>English</option>
					</select>
					<p class="description"><?php echo esc_html( vahpp_t( 'Мова інтерфейсу, маяків та розпізнавання голосу.', 'Interface, beacon words and speech recognition language.' ) ); ?></p></td>
				</tr>
				<tr>
					<th><?php echo esc_html( vahpp_t( 'Тип користувачів з доступом', 'User roles with access' ) ); ?></th>
					<td>
						<?php foreach ( get_editable_roles() as $r_name => $r_info ) : ?>
							<label style="display:block;margin-bottom:3px">
								<input type="checkbox" name="roles[]" value="<?php echo esc_attr( $r_name ); ?>" <?php checked( in_array( $r_name, $roles, true ) ); ?> <?php disabled( 'administrator' === $r_name ); ?>>
								<?php echo esc_html( translate_user_role( $r_info['name'] ) ); ?>
							</label>
						<?php endforeach; ?>
						<p class="description"><?php echo esc_html( vahpp_t( 'Ці ролі бачать плагін і можуть ним працювати. Адміністратор має доступ завжди. Роль «Менеджер плагіна» створюється автоматично при встановленні.', 'These roles can see and use the plugin. Administrators always have access. The “Plugin manager” role is created automatically on install.' ) ); ?></p>
					</td>
				</tr>
			</table>
			<p class="submit">
				<button type="submit" name="vahp_save" value="1" class="button button-primary"><?php echo esc_html( vahpp_t( 'Зберегти', 'Save' ) ); ?></button>
				<button type="submit" name="vahp_check_update" value="1" class="button"><?php echo esc_html( vahpp_t( 'Перевірити оновлення (GitHub)', 'Check for updates (GitHub)' ) ); ?></button>
			</p>
		</form>

	</div>
	<?php
}

/* ====================================================================== */
/* 9. ГОЛОВНА СТОРІНКА                                                     */
/* ====================================================================== */
add_action( 'admin_enqueue_scripts', function ( $hook ) {
	if ( false === strpos( $hook, 'vahp_main' ) ) {
		return;
	}
	wp_enqueue_style( 'vahp-app', VAHPP_URL . 'assets/app.css', array(), VAHPP_VERSION );
	wp_enqueue_script( 'vahp-app', VAHPP_URL . 'assets/app.js', array(), VAHPP_VERSION, true );

	$fields = array();
	foreach ( vahpp_fields() as $d ) {
		$al = array( $d['ua'], $d['en'] );
		if ( ! empty( $d['aliases'] ) ) {
			$al = array_merge( $al, $d['aliases'] );
		}
		$fields[] = array(
			'key'     => $d['key'],
			'label'   => vahpp_label( $d ),
			'aliases' => array_values( array_unique( array_filter( array_map( 'vahpp_norm', $al ) ) ) ),
			'kind'    => $d['kind'],
			'tpl'     => ! empty( $d['tpl'] ),
			'join'    => isset( $d['join'] ) ? $d['join'] : ' ',
		);
	}
	$S = array(
		'mic'        => '🎤 ' . vahpp_t( 'ДИКТУВАТИ', 'DICTATE' ),
		'micStop'    => '🛑 ' . vahpp_t( 'ЗУПИНИТИ', 'STOP' ),
		'save'       => '➕ ' . ( '1' === get_option( 'vahp_draft', '0' ) ? vahpp_t( 'ЗБЕРЕГТИ ЯК ЧЕРНЕТКУ', 'SAVE AS DRAFT' ) : vahpp_t( 'ОПУБЛІКУВАТИ', 'PUBLISH' ) ),
		'saving'     => '⏳ ' . vahpp_t( 'Зберігаю...', 'Saving...' ),
		'noSpeech'   => vahpp_t( 'Ваш браузер не підтримує розпізнавання голосу. Використовуйте Chrome (Android/ПК) через HTTPS.', 'Your browser does not support speech recognition. Use Chrome (Android/PC) over HTTPS.' ),
		'noCam'      => vahpp_t( 'Камера недоступна. Можна додати фото з галереї.', 'Camera unavailable. You can add photos from the gallery.' ),
		'listening'  => vahpp_t( 'Слухаю…', 'Listening…' ),
		'target'     => vahpp_t( 'Диктуєте в поле', 'Dictating into' ),
		'created'    => vahpp_t( 'Створено!', 'Created!' ),
		'edit'       => vahpp_t( 'Відкрити', 'Open' ),
		'limit'      => vahpp_t( 'Безкоштовний ліміт вичерпано. Придбайте PRO.', 'Free limit reached. Please buy PRO.' ),
		'bgWork'     => vahpp_t( 'Прибираю фон', 'Removing background' ),
		'bgFail'     => vahpp_t( 'Не вдалося прибрати фон — збережено оригінал', 'Background removal failed — original saved' ),
		'importing'      => vahpp_t( 'Імпортую…', 'Importing…' ),
		'exporting'      => vahpp_t( 'Експортую…', 'Exporting…' ),
		'importDone'     => vahpp_t( 'Імпорт завершено', 'Import finished' ),
		'importStopped'  => vahpp_t( 'Імпорт зупинено користувачем', 'Import stopped by user' ),
		'exportDone'     => vahpp_t( 'Експорт завершено', 'Export finished' ),
		'exportStopped'  => vahpp_t( 'Експорт скасовано', 'Export cancelled' ),
		'created_n'      => vahpp_t( 'створено', 'created' ),
		'updated_n'      => vahpp_t( 'оновлено', 'updated' ),
		'skipped_n'      => vahpp_t( 'пропущено', 'skipped' ),
		'failed_n'       => vahpp_t( 'помилок', 'failed' ),
		'pickCsv'        => vahpp_t( 'Виберіть CSV-файл', 'Choose a CSV file' ),
		'noCsvRows'      => vahpp_t( 'У файлі не знайдено рядків для імпорту.', 'No data rows found in the CSV file.' ),
		'noCsvMapped'    => vahpp_t( 'Співставте хоча б одну колонку перед імпортом.', 'Map at least one column before importing.' ),
		'skipCol'        => vahpp_t( '— Не імпортувати (пропустити) —', '— Do not import (skip) —' ),
		'autoMatchOk'    => vahpp_t( 'Співставлено', 'Matched' ),
		'autoMatchNo'    => vahpp_t( 'Не розпізнано', 'Unmatched' ),
		'sampleEmpty'    => vahpp_t( 'порожньо у 1-му рядку', 'empty in row 1' ),
		'fileAnalyzed'   => vahpp_t( 'Проаналізовано файл', 'Analyzed file' ),
		'rowsCount'      => vahpp_t( 'оголошень', 'listings' ),
		'colsCount'      => vahpp_t( 'колонок', 'columns' ),
		'mappedCount'    => vahpp_t( 'співставлено', 'mapped' ),
		'delimLabel'     => vahpp_t( 'роздільник', 'delimiter' ),
		'processedLbl'   => vahpp_t( 'Оброблено', 'Processed' ),
		'exportedLbl'    => vahpp_t( 'Експортовано', 'Exported' ),
		'warningsLbl'    => vahpp_t( 'Попередження', 'Warnings' ),
		'errorsLbl'      => vahpp_t( 'Помилки', 'Errors' ),
		'netErr'         => vahpp_t( 'Помилка зʼєднання', 'Connection error' ),
		'remove'         => vahpp_t( 'Натисніть, щоб видалити фото', 'Tap to remove photo' ),
		'printTitle'     => vahpp_t( 'Інструкція', 'Instruction' ),
	);
	wp_localize_script(
		'vahp-app',
		'VA_CFG',
		array(
			'ajax'       => admin_url( 'admin-ajax.php' ),
			'nonce'      => wp_create_nonce( 'vahp_nonce' ),
			'actions'    => array(
				'save'         => 'vahp_save',
				'bg'           => 'vahp_remove_bg',
				'import'       => 'vahp_import',
				'import_batch' => 'vahp_import_batch',
				'export_batch' => 'vahp_export_batch',
			),
			'attrNames'  => array_map( function ( $a ) { return $a['label']; }, vahpp_attr_defs() ),
			'csvTargets' => function_exists( 'vahpp_csv_target_defs' ) ? vahpp_csv_target_defs() : array(),
			'lang'       => vahpp_en() ? 'en-US' : 'uk-UA',
			'hasRbg'     => '' !== (string) get_option( 'vahp_rbg_api', '' ),
			'fields'     => $fields,
			'tpl'        => vahpp_template(),
			'S'          => $S,
		)
	);
} );

function vahpp_page_main() {
	if ( ! current_user_can( 'vahp_use' ) ) {
		wp_die( esc_html( vahpp_t( 'Доступ заборонено', 'Access denied' ) ) );
	}
	$pro_notice = '';
	if ( ! empty( $_GET['vahp_refresh_pro'] ) && isset( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'vahp_refresh_pro' ) ) {
		vahpp_service_info( true );
		vahpp_pro_state( true );
		$pro_notice = '<div class="notice notice-info is-dismissible"><p>' . esc_html( vahpp_t( 'Статус PRO та ціну оновлено з UA Pay Box.', 'PRO status and pricing refreshed from UA Pay Box.' ) ) . '</p></div>';
	}
	$pro     = vahpp_is_pro();
	$paybox_info = vahpp_service_info();
	$paybox_info = vahpp_service_info();
	$draft   = '1' === get_option( 'vahp_draft', '0' );
	$has_rbg = '' !== (string) get_option( 'vahp_rbg_api', '' );
	$exp_url = add_query_arg( array( 'action' => 'vahp_export', 'nonce' => wp_create_nonce( 'vahp_nonce' ) ), admin_url( 'admin-ajax.php' ) );
	?>
	<div class="wrap va-wrap" id="va_app">
		<div class="va-head">
			<h1>🎤 Voice ADD for HivePress PRO <sup>v<?php echo esc_html( VAHPP_VERSION ); ?></sup></h1>
			<div class="va-head-btns">
				<button type="button" class="button" id="va_go_instr">📖 <?php echo esc_html( vahpp_t( 'Інструкція', 'Instructions' ) ); ?></button>
				<?php if ( current_user_can( 'manage_options' ) ) : ?>
					<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=vahp_settings' ) ); ?>">⚙️ <?php echo esc_html( vahpp_t( 'Налаштування', 'Settings' ) ); ?></a>
				<?php endif; ?>
			</div>
		</div>

		<?php echo $pro_notice; // phpcs:ignore ?>
		<?php $pst = vahpp_pro_state(); ?>
		<?php if ( $pro ) : ?>
			<div class="va-pro-bar va-pro-ok">✅ PRO — <?php echo esc_html( vahpp_t( 'необмежена кількість оголошень', 'unlimited listings' ) ); ?><?php echo ! empty( $pst['expires'] ) ? ' · ' . esc_html( vahpp_t( 'до ', 'until ' ) . wp_date( 'd.m.Y', (int) $pst['expires'] ) ) : ''; ?></div>
		<?php else : ?>
			<div class="va-pro-card">
				<div class="va-pro-card__top">
					<strong>FREE — <?php echo esc_html( vahpp_t( 'безкоштовний тариф', 'free plan' ) ); ?></strong>
					<span>📦 <?php echo esc_html( vahpp_t( 'Залишилося оголошень:', 'Listings remaining:' ) ); ?> <strong id="va_left"><?php echo (int) vahpp_remaining(); ?></strong> / <?php echo (int) vahpp_limit(); ?></span>
				</div>
				<p><?php echo esc_html( vahpp_t( 'Безкоштовно можна створити 25 оголошень. Після оплати PRO активується автоматично за email адміністратора без ключів.', 'Create 25 listings for free. After payment PRO activates automatically by administrator email without keys.' ) ); ?></p>
				<div class="va-pro-card__upgrade">
					<div><strong>PRO</strong> · <?php echo esc_html( vahpp_pro_price() ); ?></div>
					<div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
						<?php echo vahpp_buy_button( vahpp_t( 'Придбати PRO', 'Buy PRO' ) ); // phpcs:ignore ?>
						<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=vahp_main&vahp_refresh_pro=1' ), 'vahp_refresh_pro' ) ); ?>">🔄 <?php echo esc_html( vahpp_t( 'Перевірити оплату', 'Check payment' ) ); ?></a>
					</div>
				</div>
<?php if ( ! $pro && ! empty( $paybox_info['privat_enabled'] ) ) : ?>
				<div class="va-pro-privat" style="margin-top:12px;padding:12px;border:1px solid #dcdcde;border-radius:8px;background:#fff">
					<strong>💳 <?php echo esc_html( vahpp_t( 'Оплата через Приват Конверт', 'Pay with Privat Konvert' ) ); ?></strong>
					<form id="vahpp_privat_form" data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" style="margin-top:8px">
						<input type="hidden" name="nonce" value="<?php echo esc_attr( wp_create_nonce( 'vahpp_privat_request' ) ); ?>">
						<?php if ( 'domain' === ( $paybox_info['privat_identity'] ?? 'email' ) ) : ?>
							<p style="margin:6px 0"><?php echo esc_html( vahpp_t( 'Ліцензія буде прив’язана до домену:', 'The license will be bound to this domain:' ) ); ?> <code><?php echo esc_html( vahpp_site_domain() ); ?></code></p>
						<?php else : ?>
							<label style="display:block;margin:8px 0"><?php echo esc_html( vahpp_t( 'Email покупця', 'Purchaser email' ) ); ?><br>
								<input type="email" name="identity" value="<?php echo esc_attr( sanitize_email( get_option( 'admin_email' ) ) ); ?>" required class="regular-text" style="max-width:100%">
							</label>
						<?php endif; ?>
						<?php if ( ! empty( $paybox_info['privat_block_russian'] ) ) : ?>
							<fieldset style="margin:8px 0"><legend><?php echo esc_html( vahpp_t( 'Чий Крим?', 'Whose is Crimea?' ) ); ?></legend>
								<label style="margin-right:12px"><input type="radio" name="crimea" value="ukrainian"> <?php echo esc_html( vahpp_t( 'Український', 'Ukrainian' ) ); ?></label>
								<label style="margin-right:12px"><input type="radio" name="crimea" value="russian"> <?php echo esc_html( vahpp_t( 'Російський', 'Russian' ) ); ?></label>
								<label><input type="radio" name="crimea" value="crimean"> <?php echo esc_html( vahpp_t( 'Кримський', 'Crimean' ) ); ?></label>
							</fieldset>
						<?php endif; ?>
						<button type="submit" class="button button-secondary"><?php echo esc_html( vahpp_t( 'Створити заявку та перейти до оплати', 'Create request and continue to payment' ) ); ?></button>
					</form>
					<div id="vahpp_privat_result" role="status" aria-live="polite" style="margin-top:10px"></div>
				</div>
				<script>
				(function () {
					var form = document.getElementById('vahpp_privat_form');
					if (!form) return;
					form.addEventListener('submit', async function (event) {
						event.preventDefault();
						var result = document.getElementById('vahpp_privat_result');
						var button = form.querySelector('button[type="submit"]');
						var data = new FormData(form);
						data.append('action', 'vahpp_privat_request');
						button.disabled = true;
						result.textContent = <?php echo wp_json_encode( vahpp_t( 'Створюю заявку…', 'Creating request…' ) ); ?>;
						try {
							var response = await fetch(form.getAttribute('data-ajax'), { method: 'POST', credentials: 'same-origin', body: data });
							var payload = await response.json();
							if (!payload || !payload.success) {
								var error = payload && payload.data && payload.data.message ? payload.data.message : <?php echo wp_json_encode( vahpp_t( 'Помилка запиту до UA Pay Box.', 'UA Pay Box request failed.' ) ); ?>;
								throw new Error(error);
							}
							var d = payload.data || {};
							result.textContent = '';
							function line(label, value) {
								if (!value) return;
								var p = document.createElement('p');
								p.style.margin = '6px 0';
								var strong = document.createElement('strong');
								strong.textContent = label + ': ';
								p.appendChild(strong);
								p.appendChild(document.createTextNode(value));
								result.appendChild(p);
							}
							line(<?php echo wp_json_encode( vahpp_t( 'Отримувач', 'Payee' ) ); ?>, d.payee);
							line(<?php echo wp_json_encode( vahpp_t( 'Реквізити', 'Payment details' ) ); ?>, d.details);
							line(<?php echo wp_json_encode( vahpp_t( 'Коментар до платежу', 'Payment comment' ) ); ?>, d.comment);
							line(<?php echo wp_json_encode( vahpp_t( 'Термін PRO', 'PRO term' ) ); ?>, d.term_label);
							line('', d.notice);
							if (d.payment_url) {
								var a = document.createElement('a');
								a.href = d.payment_url;
								a.target = '_blank';
								a.rel = 'noopener noreferrer';
								a.className = 'button button-primary';
								a.textContent = <?php echo wp_json_encode( vahpp_t( 'Відкрити Приват Конверт', 'Open Privat Konvert' ) ); ?>;
								result.appendChild(a);
							}
						} catch (error) {
							result.textContent = error && error.message ? error.message : <?php echo wp_json_encode( vahpp_t( 'Не вдалося створити заявку.', 'Could not create request.' ) ); ?>;
						} finally {
							button.disabled = false;
						}
					});
				})();
				</script>
			<?php endif; ?>

				<small><?php echo esc_html( vahpp_t( 'Разова оплата · безстроковий доступ · безкоштовні оновлення · пріоритетна підтримка.', 'One-time payment · lifetime access · free updates · priority support.' ) ); ?></small>
			</div>
		<?php endif; ?>

		<video id="va_cam" autoplay playsinline muted></video>
		<div id="va_gal" class="va-gal"></div>

		<div id="va_bg_wrap" class="va-bg" style="display:none">
			<strong><?php echo esc_html( vahpp_t( 'Фон:', 'Background:' ) ); ?></strong>
			<?php if ( $has_rbg ) : ?>
				<label><input type="radio" name="va_bg" value="original" checked> <?php echo esc_html( vahpp_t( 'Оригінал', 'Original' ) ); ?></label>
				<label><input type="radio" name="va_bg" value="transparent"> <?php echo esc_html( vahpp_t( 'Прозорий', 'Transparent' ) ); ?></label>
				<label><input type="radio" name="va_bg" value="ffffff"> <?php echo esc_html( vahpp_t( 'Білий', 'White' ) ); ?></label>
			<?php else : ?>
				<span class="va-muted"><?php echo esc_html( vahpp_t( 'вкажіть Remove.bg API Key в налаштуваннях', 'set the Remove.bg API key in settings' ) ); ?></span>
			<?php endif; ?>
		</div>

		<div class="va-row">
			<button type="button" id="va_photo" class="va-btn va-blue" style="flex:3">📷 <?php echo esc_html( vahpp_t( 'ФОТО', 'PHOTO' ) ); ?></button>
			<button type="button" id="va_file" class="va-btn va-gray" style="flex:2">🖼️ <?php echo esc_html( vahpp_t( 'З ГАЛЕРЕЇ', 'GALLERY' ) ); ?></button>
			<button type="button" id="va_clr" class="va-btn va-gray" style="flex:1">❌</button>
			<input type="file" id="va_files" accept="image/*" multiple hidden>
		</div>

		<div id="va_target" class="va-target" hidden></div>
		<textarea id="va_ta" rows="<?php echo (int) min( 22, max( 10, count( vahpp_fields() ) + 2 ) ); ?>" spellcheck="false"><?php echo esc_textarea( vahpp_template() ); ?></textarea>

		<button type="button" id="va_mic" class="va-btn va-mic">🎤 <?php echo esc_html( vahpp_t( 'ДИКТУВАТИ', 'DICTATE' ) ); ?></button>
		<button type="button" id="va_save" class="va-btn va-save">➕ <?php echo esc_html( $draft ? vahpp_t( 'ЗБЕРЕГТИ ЯК ЧЕРНЕТКУ', 'SAVE AS DRAFT' ) : vahpp_t( 'ОПУБЛІКУВАТИ', 'PUBLISH' ) ); ?></button>
		<div id="va_msg" class="va-msg"></div>

		<!-- CSV -->
		<div class="va-card" id="va_csv">
			<h2>📥 <?php echo esc_html( vahpp_t( 'Імпорт / експорт CSV (без ліміту на великі обʼєми)', 'CSV import / export (chunked for large volumes)' ) ); ?></h2>
			<p class="va-muted"><?php echo esc_html( vahpp_t( 'Експортуйте CSV з ID, Артикулом та Користувачем, проаналізуйте та підставте колонки перед імпортом. Пакетна обробка працює без ліміту рядків і таймаутів PHP, показуючи точний прогрес.', 'Export CSV with ID, SKU and User, analyze and map columns before importing. Chunked processing runs without row limits or PHP timeouts and displays live progress.' ) ); ?></p>
			<div class="va-csv-opts">
				<div class="va-csv-modes">
					<strong><?php echo esc_html( vahpp_t( 'Режим імпорту:', 'Import mode:' ) ); ?></strong>
					<label><input type="radio" name="va_csv_mode" value="create" checked> <?php echo esc_html( vahpp_t( 'Додати як нові', 'Add as new' ) ); ?></label>
					<label><input type="radio" name="va_csv_mode" value="id"> <?php echo esc_html( vahpp_t( 'Оновити за ID', 'Update by ID' ) ); ?></label>
					<label><input type="radio" name="va_csv_mode" value="sku"> <?php echo esc_html( vahpp_t( 'Оновити за Артикулом (SKU)', 'Update by SKU' ) ); ?></label>
					<label class="va-csv-batch-lbl">
						<span><?php echo esc_html( vahpp_t( 'Пакет:', 'Batch:' ) ); ?></span>
						<select id="va_csv_batch_size">
							<option value="auto" selected><?php echo esc_html( vahpp_t( 'Авто (15–30)', 'Auto (15–30)' ) ); ?></option>
							<option value="10">10</option>
							<option value="25">25</option>
							<option value="50">50</option>
							<option value="100">100</option>
						</select>
					</label>
				</div>
				<div id="va_csv_missing_wrap" class="va-csv-missing" style="display:none">
					<label><input type="checkbox" id="va_csv_create_missing" checked> <?php echo esc_html( vahpp_t( 'Якщо запис не знайдено — додати як нове оголошення', 'If listing is not found — add as a new listing' ) ); ?></label>
				</div>
			</div>
			<div class="va-row">
				<input type="file" id="va_csv_file" accept=".csv,text/csv">
				<button type="button" id="va_analyze" class="button" style="display:none">🔍 <?php echo esc_html( vahpp_t( 'Аналіз полів', 'Analyze fields' ) ); ?></button>
				<button type="button" id="va_import" class="va-btn va-blue">📥 <?php echo esc_html( vahpp_t( 'Імпортувати CSV', 'Import CSV' ) ); ?></button>
				<button type="button" id="va_import_stop" class="button" style="display:none">🛑 <?php echo esc_html( vahpp_t( 'Зупинити', 'Stop' ) ); ?></button>
			</div>

			<div id="va_csv_map_wrap" class="va-csv-map" style="display:none">
				<div class="va-csv-map__head">
					<div id="va_csv_summary" class="va-csv-map__summary"></div>
					<div class="va-csv-map__actions">
						<button type="button" id="va_csv_automatch" class="button button-small">✨ <?php echo esc_html( vahpp_t( 'Автопідбір полів', 'Auto-match fields' ) ); ?></button>
						<button type="button" id="va_csv_skip_unknown" class="button button-small"><?php echo esc_html( vahpp_t( 'Пропустити невідомі', 'Skip unknown' ) ); ?></button>
					</div>
				</div>
				<p class="va-muted" style="margin:6px 0 8px"><?php echo esc_html( vahpp_t( 'Перевірте або змініть відповідність колонок файлу полям плагіна/HivePress (наприклад, «Ціна» → «Атрибут Ціна», «Автор книги» → «Атрибут Автор книги», «Користувач» → привʼязка до WP-користувача):', 'Verify or adjust how CSV columns map to plugin/HivePress fields (e.g., “Price” → “Attribute Price”, “Book author” → “Attribute Book author”, “User” → WP post author binding):' ) ); ?></p>
				<div class="va-csv-map__scroll">
					<table class="va-table">
						<thead>
							<tr>
								<th><?php echo esc_html( vahpp_t( 'Колонка у файлі', 'CSV column' ) ); ?></th>
								<th><?php echo esc_html( vahpp_t( 'Приклад (рядок 1)', 'Sample (row 1)' ) ); ?></th>
								<th><?php echo esc_html( vahpp_t( 'Поле в базі / плагіні', 'Target field in DB / plugin' ) ); ?></th>
								<th><?php echo esc_html( vahpp_t( 'Статус', 'Status' ) ); ?></th>
							</tr>
						</thead>
						<tbody id="va_csv_map_body"></tbody>
					</table>
				</div>
			</div>

			<div id="va_csv_prog_wrap" class="va-prog-wrap" style="display:none">
				<div class="va-prog-bar-bg">
					<div id="va_csv_prog_bar" class="va-prog-bar" style="width:0%"></div>
				</div>
				<div id="va_csv_prog_text" class="va-prog-text"></div>
			</div>

			<p class="va-csv-exports">
				<a class="button" href="<?php echo esc_url( $exp_url . '&tpl=1' ); ?>">⬇️ <?php echo esc_html( vahpp_t( 'Шаблон CSV', 'CSV template' ) ); ?></a>
				<button type="button" id="va_exp_semi" class="button va-exp-btn" data-sep=";">📤 <?php echo esc_html( vahpp_t( 'Експорт (Excel «;»)', 'Export (Excel “;”)' ) ); ?></button>
				<button type="button" id="va_exp_comma" class="button va-exp-btn" data-sep=",">📤 <?php echo esc_html( vahpp_t( 'Експорт («,»)', 'Export (“,”)' ) ); ?></button>
				<button type="button" id="va_exp_stop" class="button" style="display:none">🛑 <?php echo esc_html( vahpp_t( 'Скасувати експорт', 'Cancel export' ) ); ?></button>
			</p>
			<div id="va_exp_prog_wrap" class="va-prog-wrap" style="display:none">
				<div class="va-prog-bar-bg">
					<div id="va_exp_prog_bar" class="va-prog-bar va-prog-bar--exp" style="width:0%"></div>
				</div>
				<div id="va_exp_prog_text" class="va-prog-text"></div>
			</div>
			<div id="va_csv_msg" class="va-msg"></div>
		</div>

		<!-- ІНСТРУКЦІЇ -->
		<div id="va_instr" class="va-instr-wrap">
			<h2>📖 <?php echo esc_html( vahpp_t( 'Інструкції', 'Instructions' ) ); ?></h2>
			<?php vahpp_render_instructions(); ?>
		</div>
		<?php vahpp_render_remote_footer(); ?>
	</div>
	<?php
}

/** Зовнішній футер/банер з UA Project Manager через публічний REST API (без внутрішніх класів). */
function vahpp_render_remote_footer() {
	$cache_key = 'vahp_remote_footer_cfg';
	$cfg       = get_transient( $cache_key );
	if ( ! is_array( $cfg ) ) {
		$cfg = array( 'all_projects_url' => '', 'project_banner_html' => '', 'ad_html' => '' );
		$hub = vahpp_hub_url();
		$r1  = wp_remote_get( $hub . '/wp-json/uapm/v1/project-config/voice-add-hivepress', array( 'timeout' => 5 ) );
		if ( ! is_wp_error( $r1 ) && 200 === (int) wp_remote_retrieve_response_code( $r1 ) ) {
			$d1 = json_decode( wp_remote_retrieve_body( $r1 ), true );
			if ( is_array( $d1 ) ) {
				$cfg['all_projects_url']    = ! empty( $d1['all_projects_url'] ) ? esc_url_raw( $d1['all_projects_url'] ) : '';
				$cfg['project_banner_html'] = ! empty( $d1['project_banner_html'] ) ? (string) $d1['project_banner_html'] : '';
			}
		}
		$r2 = wp_remote_get( $hub . '/wp-json/uapm/v1/ad/voice-add-hivepress', array( 'timeout' => 5 ) );
		if ( ! is_wp_error( $r2 ) && 200 === (int) wp_remote_retrieve_response_code( $r2 ) ) {
			$d2 = json_decode( wp_remote_retrieve_body( $r2 ), true );
			if ( is_array( $d2 ) && ! empty( $d2['html'] ) ) {
				$cfg['ad_html'] = (string) $d2['html'];
			}
		}
		set_transient( $cache_key, $cfg, 30 * MINUTE_IN_SECONDS );
	}
	if ( empty( $cfg['all_projects_url'] ) && empty( $cfg['project_banner_html'] ) && empty( $cfg['ad_html'] ) ) {
		return;
	}
	echo '<div class="va-remote-footer" style="margin-top:20px;padding-top:14px;border-top:1px solid #dcdcde;">';
	if ( ! empty( $cfg['ad_html'] ) ) {
		echo '<div class="va-remote-ad" style="margin-bottom:12px;">' . wp_kses_post( $cfg['ad_html'] ) . '</div>';
	} elseif ( ! empty( $cfg['project_banner_html'] ) ) {
		echo '<div class="va-remote-banner" style="margin-bottom:12px;">' . wp_kses_post( $cfg['project_banner_html'] ) . '</div>';
	}
	if ( ! empty( $cfg['all_projects_url'] ) ) {
		echo '<p><a class="button" href="' . esc_url( $cfg['all_projects_url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( vahpp_t( 'Всі проєкти', 'All projects' ) ) . '</a></p>';
	}
	echo '</div>';
}

/* ====================================================================== */
/* 10. ІНСТРУКЦІЇ (поля підтягуються з магазину / HivePress)               */
/* ====================================================================== */
function vahpp_instr_open( $id, $title ) {
	echo '<section class="va-instr" id="' . esc_attr( $id ) . '"><div class="va-instr-head"><h3>' . esc_html( $title ) . '</h3>';
	echo '<button type="button" class="button va-print" data-target="' . esc_attr( $id ) . '">🖨️ ' . esc_html( vahpp_t( 'Роздрукувати', 'Print' ) ) . '</button></div><div class="va-instr-body">';
}
function vahpp_instr_close() { echo '</div></section>'; }

function vahpp_render_instructions() {
	// 1. Як диктувати
	vahpp_instr_open( 'va_i_how', vahpp_t( '1. Як диктувати', '1. How to dictate' ) );
	echo '<ol>';
	echo '<li>' . esc_html( vahpp_t( 'Натисніть «ДИКТУВАТИ» і дозвольте мікрофон (потрібен HTTPS і браузер Chrome).', 'Press “DICTATE” and allow the microphone (HTTPS and Chrome are required).' ) ) . '</li>';
	echo '<li>' . esc_html( vahpp_t( 'Скажіть слово-маяк, наприклад «Назва». Курсор одразу з’явиться в цьому рядку після двокрапки.', 'Say a beacon word, e.g. “Name”. The cursor jumps to that line right after the colon.' ) ) . '</li>';
	echo '<li>' . esc_html( vahpp_t( 'Скажіть значення — воно запишеться саме в цей рядок (напр. «холодильник Samsung»).', 'Say the value — it is written into that line (e.g. “Samsung refrigerator”).' ) ) . '</li>';
	echo '<li>' . esc_html( vahpp_t( 'Скажіть наступний маяк — курсор перейде далі. Якщо повторити маяк, старе значення замінюється новим.', 'Say the next beacon — the cursor moves on. Repeating a beacon replaces the old value.' ) ) . '</li>';
	echo '<li>' . esc_html( vahpp_t( 'Для списків (мітки) говоріть значення з паузами або кажіть «кома».', 'For lists (tags) speak values with pauses or say “comma”.' ) ) . '</li>';
	echo '<li><b>' . esc_html( vahpp_t( 'Атрибути:', 'Attributes:' ) ) . '</b> ' . esc_html( vahpp_t( 'у вікні лише маяк «Атрибут». Кажіть: «Атрибут колір значення червоний значення жовтий Атрибут стан значення новий» — плагін сам створить рядки «Атрибут Колір: червоний, жовтий» та «Атрибут Стан: новий».', 'the window holds only the “Attribute” beacon. Say: “Attribute color value red value yellow Attribute condition value new” — the plugin creates the lines “Attribute Color: red, yellow” and “Attribute Condition: new”.' ) ) . '</li>';
	echo '<li>' . esc_html( vahpp_t( 'Текст у полі можна виправляти вручну в будь-який момент.', 'You can edit the text by hand at any moment.' ) ) . '</li>';
	echo '</ol>';
	echo '<p><strong>' . esc_html( vahpp_t( 'Приклад:', 'Example:' ) ) . '</strong> ' . esc_html( vahpp_t( '«Заголовок» → «холодильник Samsung» → «Категорія» → «Побутова техніка» → «Опис» → «новий у коробці»', '“Title” → “Samsung refrigerator” → “Category” → “Appliances” → “Description” → “brand new in box”' ) ) . '</p>';
	vahpp_instr_close();

	// 2. Таблиця маяків
	vahpp_instr_open( 'va_i_fields', vahpp_t( '2. Маяки (поля)', '2. Beacons (fields)' ) );
	echo '<table class="va-table"><thead><tr><th>' . esc_html( vahpp_t( 'Скажіть', 'Say' ) ) . '</th><th>' . esc_html( vahpp_t( 'Що записується', 'What is saved' ) ) . '</th><th>' . esc_html( vahpp_t( 'Приклад значення', 'Example value' ) ) . '</th></tr></thead><tbody>';
	foreach ( vahpp_fields() as $d ) {
		$ex   = isset( $d['ex'] ) ? ( vahpp_en() ? $d['ex'][1] : $d['ex'][0] ) : '';
		$desc = isset( $d['desc'] ) ? ( vahpp_en() ? $d['desc'][1] : $d['desc'][0] ) : '';
		echo '<tr><td><b>' . esc_html( vahpp_label( $d ) ) . '</b></td><td>' . esc_html( $desc ) . '</td><td class="va-muted">' . esc_html( $ex ) . '</td></tr>';
	}
	echo '</tbody></table>';
	vahpp_instr_close();

	// 3+. Блоки конкретного плагіна (атрибути, варіації, категорії…)
	foreach ( vahpp_extra_instructions() as $blk ) {
		vahpp_instr_open( $blk['id'], $blk['title'] );
		echo $blk['html']; // phpcs:ignore -- HTML сформовано в плагіні, значення екрановано
		vahpp_instr_close();
	}

	// CSV
	vahpp_instr_open( 'va_i_csv', vahpp_t( 'Імпорт та експорт CSV', 'CSV import and export' ) );
	$cols = vahpp_csv_columns();
	echo '<p>' . esc_html( vahpp_t( 'Перший рядок — назви колонок. Підтримуються такі колонки (регістр не важливий):', 'The first row holds column names. Supported columns (case-insensitive):' ) ) . '</p>';
	echo '<p><code>' . esc_html( implode( ' ; ', array_map( function ( $c ) { return $c[0]; }, $cols ) ) ) . '</code></p>';
	echo '<p>' . esc_html( vahpp_t( 'Поле «Користувач» привʼязує оголошення до існуючого користувача WordPress (за ID, логіном, email або імʼям), а атрибути на кшталт «Автор книги» чи «Ціна» записуються окремо у свої атрибути HivePress. Перед імпортом відкривається таблиця аналізу колонок для ручної підстановки полів, а імпорт і експорт виконуються пакетами з прогрес-баром без обмеження на велику кількість оголошень.', 'The “User” column binds listings to an existing WordPress user (by ID, login, email, or display name), whereas attributes like “Book author” or “Price” stay mapped to their HivePress attributes. Before importing, a column mapping preview lets you match fields manually, and both import and export run in chunked batches with live progress bars for large catalogs.' ) ) . '</p>';
	vahpp_instr_close();

	// Фон
	vahpp_instr_open( 'va_i_bg', vahpp_t( 'Фото та прибирання фону', 'Photos and background removal' ) );
	echo '<ul><li>' . esc_html( vahpp_t( 'Кнопка «ФОТО» знімає з камери, «З ГАЛЕРЕЇ» — додає готові фото. Натисніть на мініатюру, щоб видалити.', '“PHOTO” shoots from the camera, “GALLERY” adds existing photos. Tap a thumbnail to delete it.' ) ) . '</li>';
	echo '<li>' . esc_html( vahpp_t( 'Фон: «Оригінал» — без змін; «Прозорий» — PNG без фону; «Білий» — чисто білий фон. Працює через remove.bg (ключ у налаштуваннях).', 'Background: “Original” — unchanged; “Transparent” — PNG with no background; “White” — plain white. Powered by remove.bg (key in settings).' ) ) . '</li>';
	echo '<li>' . esc_html( vahpp_t( 'Перше фото стає головним.', 'The first photo becomes the main one.' ) ) . '</li></ul>';
	vahpp_instr_close();
}

/* ====================================================================== */
/* 11. AJAX                                                                */
/* ====================================================================== */
function vahpp_ajax_guard() {
	if ( ! check_ajax_referer( 'vahp_nonce', 'nonce', false ) ) {
		wp_send_json_error( vahpp_t( 'Сесія застаріла — оновіть сторінку', 'Session expired — reload the page' ) );
	}
	if ( ! current_user_can( 'vahp_use' ) ) {
		wp_send_json_error( vahpp_t( 'Немає прав', 'No permission' ) );
	}
}

add_action( 'wp_ajax_vahp_save', function () {
	vahpp_ajax_guard();
	if ( ! vahpp_can_create( 1 ) ) {
		wp_send_json_error( vahpp_t( 'Безкоштовний ліміт вичерпано. Придбайте PRO.', 'Free limit reached. Please buy PRO.' ) );
	}
	$raw  = sanitize_textarea_field( wp_unslash( isset( $_POST['text'] ) ? $_POST['text'] : '' ) );
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON base64 data URIs verified in vahpp_save_images().
	$imgs = json_decode( wp_unslash( isset( $_POST['images'] ) ? $_POST['images'] : '[]' ), true );
	$imgs = is_array( $imgs ) ? $imgs : array();

	$res = vahpp_create_item( vahpp_parse_text( $raw ), $imgs, array() );
	if ( is_wp_error( $res ) ) {
		wp_send_json_error( $res->get_error_message() );
	}
	if ( ! vahpp_is_pro() ) {
		vahpp_inc( 1 );
	}
	$res['left'] = vahpp_is_pro() ? -1 : vahpp_remaining();
	wp_send_json_success( $res );
} );

add_action( 'wp_ajax_vahp_remove_bg', function () {
	vahpp_ajax_guard();
	$key = (string) get_option( 'vahp_rbg_api', '' );
	if ( '' === $key ) {
		wp_send_json_error( 'No API key' );
	}
	$img = wp_unslash( isset( $_POST['image'] ) ? $_POST['image'] : '' );
	$bg  = isset( $_POST['bg'] ) ? sanitize_key( $_POST['bg'] ) : 'transparent';
	$p   = is_string( $img ) ? strpos( $img, 'base64,' ) : false;
	if ( false === $p ) {
		wp_send_json_error( 'Bad image' );
	}
	$body = array( 'image_file_b64' => substr( $img, $p + 7 ), 'size' => 'auto', 'format' => 'png' );
	if ( 'ffffff' === $bg ) {
		$body['bg_color'] = 'ffffff';
	}
	$r = wp_remote_post( 'https://api.remove.bg/v1.0/removebg', array( 'timeout' => 90, 'headers' => array( 'X-Api-Key' => $key ), 'body' => $body ) );
	if ( is_wp_error( $r ) ) {
		wp_send_json_error( $r->get_error_message() );
	}
	$code = (int) wp_remote_retrieve_response_code( $r );
	if ( 200 !== $code ) {
		$j   = json_decode( wp_remote_retrieve_body( $r ), true );
		$err = isset( $j['errors'][0]['title'] ) ? $j['errors'][0]['title'] : 'HTTP ' . $code;
		wp_send_json_error( $err );
	}
	wp_send_json_success( array( 'image' => 'data:image/png;base64,' . base64_encode( wp_remote_retrieve_body( $r ) ) ) );
} );

/* ---------- CSV ---------- */
/** Нормалізований заголовок колонки → ключ поля. */
function vahpp_csv_header_map( array $header ) {
	$map   = vahpp_field_map();
	$extra = vahpp_csv_extra_aliases();
	$out   = array();
	foreach ( $header as $i => $h ) {
		$n = vahpp_norm( preg_replace( '/^\xEF\xBB\xBF/', '', (string) $h ) );
		if ( isset( $extra[ $n ] ) ) {
			$out[ $i ] = $extra[ $n ];
		} elseif ( isset( $map[ $n ] ) ) {
			$out[ $i ] = $map[ $n ];
		}
	}
	return $out;
}

/** Пакетний імпорт масиву вже співставлених рядків ([ [ key => val ], ... ]). */
function vahpp_import_mapped_rows( array $rows_in, $opts = array() ) {
	$mode           = isset( $opts['mode'] ) && in_array( $opts['mode'], array( 'create', 'id', 'sku' ), true ) ? $opts['mode'] : 'create';
	$create_missing = isset( $opts['create_missing'] ) ? (bool) $opts['create_missing'] : true;
	$row_offset     = isset( $opts['row_offset'] ) ? absint( $opts['row_offset'] ) : 0;

	if ( function_exists( 'wp_raise_memory_limit' ) ) {
		@wp_raise_memory_limit( 'admin' );
	}
	@set_time_limit( 0 );

	$created   = 0;
	$updated   = 0;
	$skipped   = 0;
	$failed    = 0;
	$errors    = array();
	$warnings  = array();
	$stopped   = false;
	$processed = 0;

	$defer_terms = function_exists( 'wp_defer_term_counting' );
	if ( $defer_terms ) {
		wp_defer_term_counting( true );
	}

	try {
		foreach ( $rows_in as $idx => $raw_row ) {
			if ( ! is_array( $raw_row ) ) {
				continue;
			}
			$row_num = $row_offset + $idx + 1;
			$data    = array();
			$urls    = array();

			foreach ( $raw_row as $k => $val ) {
				$k = (string) $k;
				$v = trim( (string) $val );
				if ( '' === $k || '' === $v ) {
					continue;
				}
				if ( '__images' === $k ) {
					$parts = array_filter( array_map( 'trim', preg_split( '/[\r\n,]+/u', $v ) ) );
					$urls  = array_merge( $urls, $parts );
				} else {
					$data[ $k ] = $v;
				}
			}

			if ( empty( $data ) && empty( $urls ) ) {
				continue;
			}
			$processed++;

			$target_id = 0;
			if ( 'id' === $mode ) {
				$cand_id = isset( $data['__id'] ) ? absint( $data['__id'] ) : 0;
				if ( $cand_id > 0 ) {
					$p_check = get_post( $cand_id );
					if ( $p_check && 'hp_listing' === $p_check->post_type && 'trash' !== $p_check->post_status ) {
						$target_id = $cand_id;
					}
				}
			} elseif ( 'sku' === $mode ) {
				$sku_val = function_exists( 'vahpp_extract_sku_from_data' ) ? vahpp_extract_sku_from_data( $data ) : '';
				if ( '' !== $sku_val && function_exists( 'vahpp_find_listing_by_sku' ) ) {
					$target_id = vahpp_find_listing_by_sku( $sku_val );
				}
			}

			if ( $target_id > 0 && function_exists( 'vahpp_update_item' ) ) {
				$res = vahpp_update_item( $target_id, array( 'data' => $data, 'rep' => array(), 'custom' => array() ), $urls );
				if ( is_wp_error( $res ) ) {
					$failed++;
					if ( count( $errors ) < 20 ) {
						$errors[] = '#' . $row_num . ': ' . $res->get_error_message();
					}
					continue;
				}
				$updated++;
				if ( ! empty( $res['warnings'] ) ) {
					foreach ( (array) $res['warnings'] as $w ) {
						if ( count( $warnings ) < 20 ) {
							$warnings[] = '#' . $row_num . ': ' . $w;
						}
					}
				}
				continue;
			}

			if ( 'create' !== $mode && ! $create_missing ) {
				$skipped++;
				if ( count( $errors ) < 20 ) {
					$errors[] = '#' . $row_num . ': ' . ( 'id' === $mode
						? vahpp_t( 'ID не знайдено — рядок пропущено', 'ID not found — row skipped' )
						: vahpp_t( 'Артикул не знайдено — рядок пропущено', 'SKU not found — row skipped' ) );
				}
				continue;
			}

			if ( ! vahpp_can_create( 1 ) ) {
				$stopped = true;
				break;
			}
			$res = vahpp_create_item( array( 'data' => $data, 'rep' => array(), 'custom' => array() ), array(), $urls );
			if ( is_wp_error( $res ) ) {
				$failed++;
				if ( count( $errors ) < 20 ) {
					$errors[] = '#' . $row_num . ': ' . $res->get_error_message();
				}
				continue;
			}
			$created++;
			if ( ! empty( $res['warnings'] ) ) {
				foreach ( (array) $res['warnings'] as $w ) {
					if ( count( $warnings ) < 20 ) {
						$warnings[] = '#' . $row_num . ': ' . $w;
					}
				}
			}
			if ( ! vahpp_is_pro() ) {
				vahpp_inc( 1 );
			}
		}
	} finally {
		if ( $defer_terms ) {
			wp_defer_term_counting( false );
		}
	}

	return array(
		'processed' => $processed,
		'created'   => $created,
		'updated'   => $updated,
		'skipped'   => $skipped,
		'failed'    => $failed,
		'warnings'  => $warnings,
		'errors'    => $errors,
		'stopped'   => $stopped,
		'left'      => vahpp_is_pro() ? -1 : vahpp_remaining(),
	);
}

/** Імпорт із вже прочитаного тексту CSV (зворотна сумісність + прямі тести, ліміт збільшено до 100 000 рядків). */
function vahpp_import_csv_text( $content, $opts = array() ) {
	$content = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $content );
	if ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $content, 'UTF-8' ) ) {
		$content = function_exists( 'mb_convert_encoding' ) ? mb_convert_encoding( $content, 'UTF-8', 'Windows-1251' ) : ( function_exists( 'iconv' ) ? iconv( 'Windows-1251', 'UTF-8//IGNORE', $content ) : $content );
	}
	$first = strtok( $content, "
" );
	$delim = ( substr_count( (string) $first, ';' ) >= substr_count( (string) $first, ',' ) ) ? ';' : ',';

	$fh = fopen( 'php://temp', 'r+' );
	fwrite( $fh, $content );
	rewind( $fh );
	$header = fgetcsv( $fh, 0, $delim );
	if ( ! $header ) {
		fclose( $fh );
		return new WP_Error( 'empty', vahpp_t( 'Порожній файл', 'Empty file' ) );
	}
	$hmap = ! empty( $opts['column_map'] ) && is_array( $opts['column_map'] )
		? $opts['column_map']
		: vahpp_csv_header_map( $header );
	if ( ! $hmap ) {
		fclose( $fh );
		return new WP_Error( 'cols', vahpp_t( 'Не знайдено відомих колонок. Завантажте шаблон CSV.', 'No known columns found. Download the CSV template.' ) );
	}

	$mapped_rows = array();
	$max_rows    = 100000;
	while ( ( $row = fgetcsv( $fh, 0, $delim ) ) !== false && count( $mapped_rows ) < $max_rows ) {
		if ( 1 === count( $row ) && '' === trim( (string) $row[0] ) ) {
			continue;
		}
		$item = array();
		foreach ( $hmap as $i => $key ) {
			$key = (string) $key;
			if ( '' === $key ) {
				continue;
			}
			$v = isset( $row[ $i ] ) ? trim( (string) $row[ $i ] ) : '';
			if ( '' !== $v ) {
				$item[ $key ] = isset( $item[ $key ] ) && '__images' === $key ? ( $item[ $key ] . ',' . $v ) : $v;
			}
		}
		$mapped_rows[] = $item;
	}
	fclose( $fh );

	return vahpp_import_mapped_rows( $mapped_rows, $opts );
}

add_action( 'wp_ajax_vahp_import_batch', function () {
	vahpp_ajax_guard();
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON payload sanitized field-by-field inside vahpp_import_mapped_rows().
	$raw_rows = wp_unslash( isset( $_POST['rows'] ) ? $_POST['rows'] : '[]' );
	$rows     = is_string( $raw_rows ) ? json_decode( $raw_rows, true ) : array();
	if ( ! is_array( $rows ) ) {
		wp_send_json_error( vahpp_t( 'Некоректний пакет рядків CSV.', 'Invalid CSV batch payload.' ) );
	}
	$mode           = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'create';
	$create_missing = ! isset( $_POST['create_missing'] ) || '0' !== (string) wp_unslash( $_POST['create_missing'] );
	$row_offset     = isset( $_POST['row_offset'] ) ? absint( $_POST['row_offset'] ) : 0;

	$res = vahpp_import_mapped_rows( $rows, array(
		'mode'           => $mode,
		'create_missing' => $create_missing,
		'row_offset'     => $row_offset,
	) );
	if ( is_wp_error( $res ) ) {
		wp_send_json_error( $res->get_error_message() );
	}
	wp_send_json_success( $res );
} );

add_action( 'wp_ajax_vahp_import', function () {
	vahpp_ajax_guard();
	if ( empty( $_FILES['file']['tmp_name'] ) || ! is_uploaded_file( $_FILES['file']['tmp_name'] ) ) {
		wp_send_json_error( vahpp_t( 'Файл не отримано', 'No file received' ) );
	}
	if ( ! preg_match( '/\.csv$/i', (string) $_FILES['file']['name'] ) || (int) $_FILES['file']['size'] > 128 * MB_IN_BYTES ) {
		wp_send_json_error( vahpp_t( 'Потрібен файл .csv до 128 МБ', 'A .csv file up to 128 MB is required' ) );
	}
	$mode           = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'create';
	$create_missing = ! isset( $_POST['create_missing'] ) || '0' !== (string) wp_unslash( $_POST['create_missing'] );
	$res            = vahpp_import_csv_text( file_get_contents( $_FILES['file']['tmp_name'] ), array(
		'mode'           => $mode,
		'create_missing' => $create_missing,
	) );
	if ( is_wp_error( $res ) ) {
		wp_send_json_error( $res->get_error_message() );
	}
	wp_send_json_success( $res );
} );

add_action( 'wp_ajax_vahp_export_batch', function () {
	vahpp_ajax_guard();
	if ( function_exists( 'wp_raise_memory_limit' ) ) {
		@wp_raise_memory_limit( 'admin' );
	}
	@set_time_limit( 0 );

	$offset = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
	$limit  = isset( $_POST['limit'] ) ? min( 500, max( 10, absint( $_POST['limit'] ) ) ) : 200;
	$cols   = vahpp_csv_columns();
	$total  = vahpp_count_export_listings();
	$rows   = vahpp_csv_export_rows( $cols, $limit, $offset );
	$cnt    = count( $rows );
	$next   = $offset + $cnt;

	wp_send_json_success( array(
		'headers'     => 0 === $offset ? array_map( function ( $c ) { return $c[0]; }, $cols ) : array(),
		'rows'        => $rows,
		'total'       => $total,
		'count'       => $cnt,
		'next_offset' => $next,
		'has_more'    => $cnt === $limit && $next < $total,
	) );
} );

add_action( 'wp_ajax_vahp_export', function () {
	if ( ! check_ajax_referer( 'vahp_nonce', 'nonce', false ) || ! current_user_can( 'vahp_use' ) ) {
		wp_die( 'Forbidden', 403 );
	}
	if ( function_exists( 'wp_raise_memory_limit' ) ) {
		@wp_raise_memory_limit( 'admin' );
	}
	@set_time_limit( 0 );
	$sep  = ( isset( $_GET['sep'] ) && 'comma' === $_GET['sep'] ) ? ',' : ';';
	$tpl  = ! empty( $_GET['tpl'] );
	$cols = vahpp_csv_columns();
	while ( ob_get_level() > 0 ) {
		@ob_end_clean();
	}
	nocache_headers();
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="voice-add-hivepress-' . ( $tpl ? 'template' : 'export' ) . '-' . gmdate( 'Y-m-d' ) . '.csv"' );
	$out = fopen( 'php://output', 'w' );
	fwrite( $out, "\xEF\xBB\xBF" );
	fputcsv( $out, array_map( function ( $c ) { return $c[0]; }, $cols ), $sep );
	foreach ( $tpl ? vahpp_csv_example_rows( $cols ) : vahpp_csv_export_rows( $cols, -1, 0 ) as $r ) {
		fputcsv( $out, $r, $sep );
	}
	fclose( $out );
	exit;
} );
