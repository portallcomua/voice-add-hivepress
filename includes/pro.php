<?php
/**
 * Комерційний PRO-модуль Voice ADD for HivePress:
 * - автооновлення з GitHub Releases (пріоритет -pro.zip)
 * - оплата й перевірка PRO через Freemius та Приват Конверт (UA Pay Box REST)
 * - прибирання фону фото через Remove.bg
 * - віддалений футер «Всі плагіни» + рекламний/проєктний банер із UA Project Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function vahpp_pro_module_loaded() {
	return true;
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
				$zip      = ! empty( $d->zipball_url ) ? $d->zipball_url : '';
				$fallback = '';
				if ( ! empty( $d->assets ) ) {
					foreach ( $d->assets as $a ) {
						if ( isset( $a->name, $a->browser_download_url ) && preg_match( '/\.zip$/i', $a->name ) ) {
							if ( $a->name === $this->slug . '-pro.zip' ) {
								$zip = $a->browser_download_url;
								break;
							}
							if ( $a->name === $this->slug . '.zip' || '' === $fallback ) {
								$fallback = $a->browser_download_url;
							}
						}
					}
					if ( '' !== $fallback && ( empty( $zip ) || $zip === ( isset( $d->zipball_url ) ? $d->zipball_url : '' ) ) ) {
						$zip = $fallback;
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
				$api_error = vahpp_t( 'GitHub API не повернув ZIP-архів релізу.', 'GitHub API did not return a release ZIP.' );
			} else {
				$err_json  = json_decode( wp_remote_retrieve_body( $resp ) );
				$api_error = ( $err_json && ! empty( $err_json->message ) )
					? 'GitHub API HTTP ' . $code . ': ' . sanitize_text_field( $err_json->message )
					: 'GitHub API HTTP ' . $code;
			}
		}

		// HTML fallback when GitHub REST API rate limit is exhausted on shared hosting.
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
		$zip = '';
		if ( preg_match_all( '~(?:https://github\.com)?/' . $repo_path . '/releases/download/[^"\'<>\s]+\.zip~i', $page_body, $zm ) ) {
			foreach ( $zm[0] as $cand ) {
				if ( false !== stripos( $cand, $this->slug . '-pro.zip' ) ) {
					$zip = $cand;
					break;
				}
			}
			if ( '' === $zip && ! empty( $zm[0][0] ) ) {
				$zip = $zm[0][0];
			}
			if ( $zip && 0 !== strpos( $zip, 'http' ) ) {
				$zip = 'https://github.com' . $zip;
			}
		}
		if ( '' === $zip ) {
			$zip = 'https://github.com/' . $this->repo . '/releases/download/' . rawurlencode( $tag ) . '/' . $this->slug . '-pro.zip';
		}
		$out = (object) array(
			'version' => $version,
			'zip'     => esc_url_raw( $zip ),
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
				'slug'        => $this->slug,
				'plugin'      => $this->basename,
				'new_version' => $r->version,
				'package'     => $r->zip,
				'url'         => $r->url,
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
			'name'          => 'Voice ADD for HivePress PRO',
			'slug'          => $this->slug,
			'version'       => $r->version,
			'download_link' => $r->zip,
			'requires_php'  => '7.4',
			'sections'      => array(
				'description' => vahpp_t(
					'Голосове додавання оголошень у HivePress з фото, прибиранням фону, атрибутами та пакетним CSV імпортом/експортом.',
					'Voice listing creation in HivePress with photos, background removal, attributes and chunked CSV import/export.'
				),
			),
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
/* 3. PRO ЧЕРЕЗ FREEMIUS ТА ПРИВАТ КОНВЕРТ (ПУБЛІЧНИЙ REST API UA PAY BOX) */
/* ====================================================================== */
function vahpp_hub_url() {
	return untrailingslashit( esc_url_raw( VAHPP_HUB ) );
}

function vahpp_extend_timeout( $seconds = 120 ) {
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( (int) $seconds ); // phpcs:ignore
	}
}

function vahpp_sync_error( $set = null ) {
	static $error = '';
	if ( null !== $set ) {
		$error = (string) $set;
	}
	return $error;
}

function vahpp_service_info( $force = false ) {
	static $req_cache = array();
	$locale = vahpp_en() ? 'en' : 'uk';
	$key    = 'vahp_service_info_' . $locale;
	if ( ! $force && isset( $req_cache[ $locale ] ) && is_array( $req_cache[ $locale ] ) ) {
		return $req_cache[ $locale ];
	}
	$saved_all = get_option( 'vahp_service_info_saved', array() );
	$saved     = ( is_array( $saved_all ) && ! empty( $saved_all[ $locale ] ) && is_array( $saved_all[ $locale ] ) ) ? $saved_all[ $locale ] : array();
	if ( ! $force ) {
		$cached = get_transient( $key );
		if ( is_array( $cached ) && ! empty( $cached ) ) {
			$req_cache[ $locale ] = $cached;
			return $cached;
		}
		if ( '__fail' === $cached ) {
			$req_cache[ $locale ] = $saved;
			return $saved;
		}
	}
	vahpp_extend_timeout( 120 );
	$url = add_query_arg( array(
		'service' => 'voice-add-hivepress',
		'locale'  => $locale,
		'email'   => sanitize_email( get_option( 'admin_email' ) ),
	), vahpp_hub_url() . '/wp-json/upb/v1/service' );
	$res = wp_remote_get( $url, array( 'timeout' => $force ? 15 : 10, 'redirection' => 2, 'headers' => array( 'Accept' => 'application/json' ) ) );
	if ( ! is_wp_error( $res ) ) {
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 === $code && is_array( $data ) && ! empty( $data ) ) {
			set_transient( $key, $data, 12 * HOUR_IN_SECONDS );
			if ( ! is_array( $saved_all ) ) {
				$saved_all = array();
			}
			$saved_all[ $locale ] = $data;
			update_option( 'vahp_service_info_saved', $saved_all, false );
			$req_cache[ $locale ] = $data;
			return $data;
		}
		if ( '' === vahpp_sync_error() ) {
			vahpp_sync_error( 'upb/v1/service HTTP ' . $code );
		}
	} elseif ( '' === vahpp_sync_error() ) {
		vahpp_sync_error( 'upb/v1/service: ' . $res->get_error_message() );
	}
	set_transient( $key, '__fail', MINUTE_IN_SECONDS );
	$req_cache[ $locale ] = $saved;
	return $saved;
}

function vahpp_checkout_url() {
	$info = vahpp_service_info();
	$base = ! empty( $info['checkout_url'] ) ? $info['checkout_url'] : ( ! empty( $info['url'] ) ? $info['url'] : 'https://checkout.freemius.com/product/46419/plan/81812/' );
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

function vahpp_site_domain() {
	$host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
	$host = strtolower( preg_replace( '/^www\./i', '', (string) $host ) );
	return sanitize_text_field( $host );
}

function vahpp_pro_state( $force = false ) {
	static $req_state = null;
	if ( ! $force && null !== $req_state ) {
		return $req_state;
	}
	if ( $force ) {
		vahpp_sync_error( '' );
		delete_transient( 'vahp_pro_fail_cooldown' );
	}
	$email         = sanitize_email( get_option( 'admin_email' ) );
	$domain        = vahpp_site_domain();
	$cache         = get_option( 'vahp_freemius_pro', array() );
	$cache         = is_array( $cache ) ? $cache : array();
	$checked       = isset( $cache['checked'] ) ? (int) $cache['checked'] : 0;
	$same_email    = isset( $cache['email'] ) && strtolower( (string) $cache['email'] ) === strtolower( (string) $email );
	$same_domain   = isset( $cache['domain'] ) && strtolower( (string) $cache['domain'] ) === strtolower( (string) $domain );
	$verified_live = $same_email && $same_domain && ! empty( $cache['verified_live'] );
	$valid_cached  = $verified_live && isset( $cache['state'] ) && in_array( $cache['state'], array( 'active', 'unlimited' ), true );
	$ttl           = $valid_cached ? HOUR_IN_SECONDS : MINUTE_IN_SECONDS;

	if ( ! $force && $verified_live && $checked && ( time() - $checked ) < $ttl ) {
		$req_state = $cache;
		return $cache;
	}
	if ( ( ! $email || ! is_email( $email ) ) && '' === $domain ) {
		$req_state = array( 'state' => 'free', 'expires' => 0, 'checked' => time(), 'email' => $email, 'domain' => $domain, 'verified_live' => false );
		return $req_state;
	}
	if ( ! $force && get_transient( 'vahp_pro_fail_cooldown' ) ) {
		$req_state = ( $valid_cached && $checked && ( time() - $checked ) <= 7 * DAY_IN_SECONDS )
			? $cache
			: array( 'state' => 'free', 'expires' => 0, 'checked' => $checked, 'email' => $email, 'domain' => $domain, 'verified_live' => false );
		return $req_state;
	}

	vahpp_extend_timeout( 120 );
	$body = array( 'service' => 'voice-add-hivepress', 'domain' => $domain );
	if ( $email && is_email( $email ) ) {
		$body['email'] = $email;
	}
	$response = wp_remote_post( vahpp_hub_url() . '/wp-json/upb/v1/license/status', array(
		'timeout'     => $force ? 15 : 10,
		'redirection' => 2,
		'headers'     => array( 'Accept' => 'application/json' ),
		'body'        => $body,
	) );

	if ( is_wp_error( $response ) ) {
		vahpp_sync_error( 'upb/v1/license/status: ' . $response->get_error_message() );
		set_transient( 'vahp_pro_fail_cooldown', 1, MINUTE_IN_SECONDS );
		$req_state = ( $valid_cached && $checked && ( time() - $checked ) <= 7 * DAY_IN_SECONDS )
			? $cache
			: array( 'state' => 'free', 'expires' => 0, 'checked' => $checked, 'email' => $email, 'domain' => $domain, 'verified_live' => false );
		return $req_state;
	}
	$code = (int) wp_remote_retrieve_response_code( $response );
	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( 200 !== $code || ! is_array( $data ) || ! array_key_exists( 'valid', $data ) || ! array_key_exists( 'environment', $data ) ) {
		vahpp_sync_error( 'upb/v1/license/status HTTP ' . $code );
		set_transient( 'vahp_pro_fail_cooldown', 1, MINUTE_IN_SECONDS );
		$req_state = ( $valid_cached && $checked && ( time() - $checked ) <= 7 * DAY_IN_SECONDS )
			? $cache
			: array( 'state' => 'free', 'expires' => 0, 'checked' => $checked, 'email' => $email, 'domain' => $domain, 'verified_live' => false );
		return $req_state;
	}

	delete_transient( 'vahp_pro_fail_cooldown' );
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
	$req_state = $state;
	return $state;
}

/** Створення заявки на оплату через Приват Конверт у центральному UA Pay Box (відповідь на «Чий Крим?» передається в Pay Box для кастомного тексту й аудіо відмови). */
/* Тимчасово закоментовано: оплата через Приват Конверт
function vahpp_ajax_privat_request() {
	check_ajax_referer( 'vahpp_privat_request', 'nonce' );
	if ( ! current_user_can( 'vahp_use' ) ) {
		wp_send_json_error( array( 'message' => vahpp_t( 'Доступ заборонено.', 'Access denied.' ) ), 403 );
	}

	vahpp_extend_timeout( 120 );
	$info = vahpp_service_info( false );
	if ( empty( $info['privat_enabled'] ) ) {
		$info = vahpp_service_info( true );
	}
	if ( empty( $info['privat_enabled'] ) ) {
		$sync_err = vahpp_sync_error();
		$msg_err  = $sync_err
			? vahpp_t( 'Не вдалося отримати налаштування Приват Конверт з uaserver.pp.ua: ', 'Failed to fetch Privat Konvert settings from uaserver.pp.ua: ' ) . $sync_err
			: vahpp_t( 'Приват Конверт не налаштований або вимкнений для цієї послуги в UA Pay Box.', 'Privat Konvert is not configured or enabled for this service in UA Pay Box.' );
		wp_send_json_error( array( 'message' => $msg_err ), $sync_err ? 502 : 400 );
	}

	$identity_mode = ( isset( $info['privat_identity'] ) && 'domain' === $info['privat_identity'] ) ? 'domain' : 'email';
	$email         = sanitize_email( get_option( 'admin_email' ) );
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
	if ( ! empty( $info['privat_block_russian'] ) && '' === $crimea ) {
		wp_send_json_error( array( 'message' => vahpp_t( 'Оберіть відповідь на запитання «Чий Крим?».', 'Choose an answer to “Whose is Crimea?”.' ) ), 400 );
	}

	$response = wp_remote_post( vahpp_hub_url() . '/wp-json/upb/v1/privat/request', array(
		'timeout'     => 45,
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
		wp_send_json_error( array(
			'message'   => $message,
			'audio_url' => ! empty( $data['audio_url'] ) ? esc_url_raw( $data['audio_url'] ) : '',
			'blocked'   => ! empty( $data['blocked'] ),
		), $code >= 400 && $code < 600 ? $code : 502 );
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
*/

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

function vahpp_limit() { return (int) apply_filters( 'vahp_free_limit', VAHPP_FREE_LIMIT ); }
function vahpp_count() { return (int) get_user_meta( get_current_user_id(), 'vahp_ops', true ); }
function vahpp_inc( $n = 1 ) { update_user_meta( get_current_user_id(), 'vahp_ops', vahpp_count() + (int) $n ); }
function vahpp_remaining() { return max( 0, vahpp_limit() - vahpp_count() ); }
function vahpp_can_create( $n = 1 ) { return vahpp_is_pro() || vahpp_count() + (int) $n <= vahpp_limit(); }

function vahpp_render_pro_card( $pro ) {
	$pst = vahpp_pro_state();
	// $paybox_info = $pro ? array() : vahpp_service_info();
	if ( $pro ) :
		?>
		<div class="va-pro-bar va-pro-ok">✅ PRO — <?php echo esc_html( vahpp_t( 'необмежена кількість оголошень', 'unlimited listings' ) ); ?><?php echo ! empty( $pst['expires'] ) ? ' · ' . esc_html( vahpp_t( 'до ', 'until ' ) . wp_date( 'd.m.Y', (int) $pst['expires'] ) ) : ''; ?></div>
		<?php
		return;
	endif;
	?>
	<div class="va-pro-card">
		<div class="va-pro-card__top">
			<strong>FREE — <?php echo esc_html( vahpp_t( 'безкоштовний тариф', 'free plan' ) ); ?></strong>
			<span>📦 <?php echo esc_html( vahpp_t( 'Залишилося оголошень:', 'Listings remaining:' ) ); ?> <strong id="va_left"><?php echo (int) vahpp_remaining(); ?></strong> / <?php echo (int) vahpp_limit(); ?></span>
		</div>
		<p><?php echo esc_html( vahpp_t( 'Безкоштовно можна створити 25 оголошень. Після оплати PRO активується автоматично за email адміністратора без ключів.', 'Create 25 listings for free. After payment PRO activates automatically by administrator email without keys.' ) ); ?></p>
		<div class="va-pro-card__upgrade">
			<div><strong>PRO</strong> · <?php echo esc_html( vahpp_pro_price() ); ?></div>
			<?php echo vahpp_buy_button( vahpp_t( 'Придбати PRO', 'Buy PRO' ) ); // phpcs:ignore ?>
		</div>
		<?php /* Тимчасово закоментовано: оплата через Приват Конверт
		if ( ! empty( $paybox_info['privat_enabled'] ) ) : ?>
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
							var errData = (payload && payload.data) ? payload.data : {};
							var errorMsg = errData.message ? errData.message : <?php echo wp_json_encode( vahpp_t( 'Помилка запиту до UA Pay Box.', 'UA Pay Box request failed.' ) ); ?>;
							result.textContent = '';
							var ep = document.createElement('p');
							ep.style.color = '#b32d2e';
							ep.style.fontWeight = '600';
							ep.textContent = errorMsg;
							result.appendChild(ep);
							if (errData.audio_url) {
								var aud = document.createElement('audio');
								aud.controls = true;
								aud.autoplay = true;
								aud.src = errData.audio_url;
								aud.style.marginTop = '8px';
								result.appendChild(aud);
							}
							return;
						}
						var d = payload.data || {};
						result.textContent = '';
						function line(label, value) {
							if (!value) return;
							var p = document.createElement('p');
							p.style.margin = '6px 0';
							if (label) {
								var strong = document.createElement('strong');
								strong.textContent = label + ': ';
								p.appendChild(strong);
							}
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
		<?php endif;
		*/ ?>
		<small><?php echo esc_html( vahpp_t( 'Разова оплата · безстроковий доступ · безкоштовні оновлення · пріоритетна підтримка.', 'One-time payment · lifetime access · free updates · priority support.' ) ); ?></small>
	</div>
	<?php
}

/** Список підтримуваних сервісів прибирання фону (заміна закритого api.remove.bg). */
function vahpp_bg_providers() {
	return array(
		'poof'       => array(
			'label'      => 'Poof.bg (api.poof.bg — ' . vahpp_t( 'до 100 фото/міс безкоштовно', 'up to 100 free/month' ) . ')',
			'url'        => 'https://api.poof.bg/v1/remove',
			'header'     => 'x-api-key',
			'file_field' => 'file',
			'fields'     => array(),
			'bg_field'   => '',
		),
		'cutoutlabs' => array(
			'label'      => 'Cutout Labs (api.cutoutlabs.com — ' . vahpp_t( 'до 150 фото/міс безкоштовно', 'up to 150 free/month' ) . ')',
			'url'        => 'https://api.cutoutlabs.com/v1.0/removebg',
			'header'     => 'X-Api-Key',
			'file_field' => 'image_file',
			'fields'     => array( 'size' => 'auto', 'format' => 'png' ),
			'bg_field'   => 'bg_color',
		),
		'photoroom'  => array(
			'label'      => 'Photoroom API (sdk.photoroom.com)',
			'url'        => 'https://sdk.photoroom.com/v1/segment',
			'header'     => 'x-api-key',
			'file_field' => 'image_file',
			'fields'     => array(),
			'bg_field'   => 'bg_color',
		),
		'clipdrop'   => array(
			'label'      => 'Clipdrop API (clipdrop-api.co)',
			'url'        => 'https://clipdrop-api.co/remove-background/v1',
			'header'     => 'x-api-key',
			'file_field' => 'image_file',
			'fields'     => array(),
			'bg_field'   => '',
		),
		'custom'     => array(
			'label'      => vahpp_t( 'Свій HTTPS endpoint (remove.bg-сумісний)', 'Custom HTTPS endpoint (remove.bg-compatible)' ),
			'url'        => '',
			'header'     => 'X-Api-Key',
			'file_field' => 'image_file',
			'fields'     => array( 'size' => 'auto', 'format' => 'png' ),
			'bg_field'   => 'bg_color',
		),
	);
}

/** Формування multipart/form-data тіла для відправки зображення без тимчасових файлів. */
function vahpp_build_multipart( $boundary, array $fields, $file_field, $filename, $mime, $bin ) {
	$eol  = "\r\n";
	$body = '';
	foreach ( $fields as $name => $value ) {
		$body .= '--' . $boundary . $eol;
		$body .= 'Content-Disposition: form-data; name="' . addcslashes( (string) $name, '"\\' ) . '"' . $eol . $eol;
		$body .= (string) $value . $eol;
	}
	$body .= '--' . $boundary . $eol;
	$body .= 'Content-Disposition: form-data; name="' . addcslashes( (string) $file_field, '"\\' ) . '"; filename="' . addcslashes( (string) $filename, '"\\' ) . '"' . $eol;
	$body .= 'Content-Type: ' . $mime . $eol . $eol;
	$body .= $bin . $eol;
	$body .= '--' . $boundary . '--' . $eol;
	return $body;
}

add_action( 'wp_ajax_vahp_remove_bg', function () {
	vahpp_ajax_guard();
	if ( ! vahpp_is_pro() ) {
		wp_send_json_error( vahpp_t( 'Потрібен активний PRO-доступ.', 'Active PRO license required.' ) );
	}
	$providers = vahpp_bg_providers();
	$provider  = sanitize_key( (string) get_option( 'vahp_rbg_provider', '' ) );
	$key       = trim( (string) get_option( 'vahp_rbg_api', '' ) );
	if ( '' === $key ) {
		wp_send_json_error( vahpp_t( 'Не вказано API-ключ сервісу прибирання фону в налаштуваннях.', 'No background removal API key configured in settings.' ) );
	}
	if ( '' === $provider || ! isset( $providers[ $provider ] ) ) {
		wp_send_json_error( vahpp_t( 'remove.bg закрив свій API (01.12.2026, помилка API Sunset). Перейдіть у Налаштування плагіна, оберіть новий сервіс (Poof.bg, Cutout Labs, Photoroom або Clipdrop) і збережіть новий API-ключ.', 'remove.bg shut down its API on Dec 1, 2026 (API Sunset). Open plugin Settings, select a new provider (Poof.bg, Cutout Labs, Photoroom, or Clipdrop), and save a new API key.' ) );
	}
	$cfg = $providers[ $provider ];
	$url = $cfg['url'];
	if ( 'custom' === $provider ) {
		$url = trim( (string) get_option( 'vahp_rbg_url', '' ) );
		if ( '' === $url || 0 !== strpos( strtolower( $url ), 'https://' ) || ! wp_http_validate_url( $url ) ) {
			wp_send_json_error( vahpp_t( 'Вкажіть коректний HTTPS URL у полі «Свій endpoint» в налаштуваннях.', 'Enter a valid HTTPS URL in the Custom endpoint field in settings.' ) );
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( 'api.remove.bg' === $host || 'www.api.remove.bg' === $host ) {
			wp_send_json_error( vahpp_t( 'Сервіс api.remove.bg закрито (01.12.2026, API Sunset). Оберіть інший сервіс у налаштуваннях.', 'api.remove.bg was shut down on Dec 1, 2026 (API Sunset). Select another provider in settings.' ) );
		}
	}
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated as base64 image below.
	$img = wp_unslash( isset( $_POST['image'] ) ? $_POST['image'] : '' );
	$bg  = isset( $_POST['bg'] ) ? sanitize_key( wp_unslash( $_POST['bg'] ) ) : 'transparent';
	if ( ! in_array( $bg, array( 'transparent', 'ffffff' ), true ) ) {
		$bg = 'transparent';
	}
	$p = is_string( $img ) ? strpos( $img, 'base64,' ) : false;
	if ( false === $p ) {
		wp_send_json_error( 'Bad image' );
	}
	$b64  = substr( $img, $p + 7 );
	$bin  = base64_decode( $b64, true );
	$info = $bin ? @getimagesizefromstring( $bin ) : false;
	if ( ! $bin || strlen( $bin ) > 10 * MB_IN_BYTES || ! $info || empty( $info['mime'] ) ) {
		wp_send_json_error( vahpp_t( 'Некоректне або занадто велике зображення (до 10 МБ).', 'Invalid or oversized image (max 10 MB).' ) );
	}
	$mime_map = array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/webp' => 'webp',
	);
	$mime = strtolower( (string) $info['mime'] );
	if ( ! isset( $mime_map[ $mime ] ) ) {
		wp_send_json_error( vahpp_t( 'Підтримуються лише JPG, PNG та WebP.', 'Only JPG, PNG and WebP images are supported.' ) );
	}
	$fields = $cfg['fields'];
	if ( 'ffffff' === $bg && '' !== $cfg['bg_field'] ) {
		$fields[ $cfg['bg_field'] ] = 'ffffff';
	}
	$boundary = 'vaBg_' . wp_generate_password( 24, false, false );
	$body     = vahpp_build_multipart( $boundary, $fields, $cfg['file_field'], 'photo.' . $mime_map[ $mime ], $mime, $bin );
	$r        = wp_safe_remote_post(
		$url,
		array(
			'timeout' => 90,
			'headers' => array(
				$cfg['header'] => $key,
				'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
			),
			'body'    => $body,
		)
	);
	if ( is_wp_error( $r ) ) {
		wp_send_json_error( $r->get_error_message() );
	}
	$code = (int) wp_remote_retrieve_response_code( $r );
	$out  = wp_remote_retrieve_body( $r );
	if ( 200 !== $code ) {
		$j   = json_decode( $out, true );
		$err = '';
		if ( is_array( $j ) ) {
			if ( ! empty( $j['errors'][0]['title'] ) ) {
				$err = (string) $j['errors'][0]['title'];
			} elseif ( ! empty( $j['error'] ) && is_string( $j['error'] ) ) {
				$err = $j['error'];
			} elseif ( ! empty( $j['message'] ) && is_string( $j['message'] ) ) {
				$err = $j['message'];
			}
		}
		if ( '' === $err ) {
			$err = 'HTTP ' . $code;
		}
		if ( 410 === $code || false !== stripos( $err, 'sunset' ) ) {
			$err .= ' — ' . vahpp_t( 'цей сервіс вимкнено. Оберіть інший (Poof.bg, Cutout Labs, Photoroom або Clipdrop) у налаштуваннях.', 'this service was shut down. Choose another provider (Poof.bg, Cutout Labs, Photoroom, or Clipdrop) in settings.' );
		} elseif ( in_array( $code, array( 401, 403 ), true ) ) {
			$err .= ' — ' . vahpp_t( 'перевірте, що API-ключ відповідає обраному сервісу.', 'verify that your API key matches the selected provider.' );
		}
		wp_send_json_error( $err );
	}
	if ( strlen( $out ) < 8 || "\x89PNG\r\n\x1a\n" !== substr( $out, 0, 8 ) ) {
		wp_send_json_error( vahpp_t( 'Сервіс повернув некоректний PNG.', 'Service returned an invalid PNG.' ) );
	}
	wp_send_json_success( array( 'image' => 'data:image/png;base64,' . base64_encode( $out ) ) );
} );

/** Зовнішній футер/банер з UA Project Manager (кнопка «Всі плагіни» + банер/реклама). */
function vahpp_render_remote_footer( $force = false ) {
	$cache_key = 'vahp_remote_footer_cfg_v2';
	if ( $force ) {
		delete_transient( 'vahp_remote_footer_cfg' );
		delete_transient( $cache_key );
	}
	$cfg = get_transient( $cache_key );
	if ( ! is_array( $cfg ) ) {
		vahpp_extend_timeout( 30 );
		$saved      = get_option( 'vahp_remote_footer_saved', array() );
		$cfg        = array( 'all_projects_url' => '', 'project_banner_html' => '', 'ad_html' => '' );
		$hub        = vahpp_hub_url();
		$candidates = array( 'voice-add-hivepress-pro', 'voice-add-hivepress' );
		$found_slug = '';
		$ok1        = false;
		$ok2        = false;
		foreach ( $candidates as $cand_slug ) {
			$r1 = wp_remote_get( $hub . '/wp-json/uapm/v1/project-config/' . $cand_slug, array( 'timeout' => $force ? 10 : 8 ) );
			if ( ! is_wp_error( $r1 ) && 200 === (int) wp_remote_retrieve_response_code( $r1 ) ) {
				$d1 = json_decode( wp_remote_retrieve_body( $r1 ), true );
				if ( is_array( $d1 ) ) {
					$ok1                        = true;
					$found_slug                 = $cand_slug;
					$cfg['all_projects_url']    = ! empty( $d1['all_projects_url'] ) ? esc_url_raw( $d1['all_projects_url'] ) : '';
					$cfg['project_banner_html'] = ! empty( $d1['project_banner_html'] ) ? (string) $d1['project_banner_html'] : '';
					break;
				}
			}
		}
		$ad_slugs = '' !== $found_slug ? array( $found_slug ) : $candidates;
		foreach ( $ad_slugs as $cand_slug ) {
			$r2 = wp_remote_get( $hub . '/wp-json/uapm/v1/ad/' . $cand_slug, array( 'timeout' => $force ? 10 : 8 ) );
			if ( ! is_wp_error( $r2 ) && 200 === (int) wp_remote_retrieve_response_code( $r2 ) ) {
				$d2 = json_decode( wp_remote_retrieve_body( $r2 ), true );
				if ( is_array( $d2 ) ) {
					$ok2            = true;
					$cfg['ad_html'] = ( ! empty( $d2['active'] ) && ! empty( $d2['html'] ) ) ? (string) $d2['html'] : '';
					break;
				}
			}
		}
		if ( $ok1 && $ok2 ) {
			set_transient( $cache_key, $cfg, 30 * MINUTE_IN_SECONDS );
			update_option( 'vahp_remote_footer_saved', $cfg, false );
		} else {
			if ( is_array( $saved ) && ( ! empty( $saved['all_projects_url'] ) || ! empty( $saved['project_banner_html'] ) || ! empty( $saved['ad_html'] ) ) ) {
				$cfg = array(
					'all_projects_url'    => ! empty( $cfg['all_projects_url'] ) ? $cfg['all_projects_url'] : ( ! empty( $saved['all_projects_url'] ) ? $saved['all_projects_url'] : '' ),
					'project_banner_html' => ! empty( $cfg['project_banner_html'] ) ? $cfg['project_banner_html'] : ( ! empty( $saved['project_banner_html'] ) ? $saved['project_banner_html'] : '' ),
					'ad_html'             => ! empty( $cfg['ad_html'] ) ? $cfg['ad_html'] : ( ! empty( $saved['ad_html'] ) ? $saved['ad_html'] : '' ),
				);
			}
			set_transient( $cache_key, $cfg, 2 * MINUTE_IN_SECONDS );
		}
	}
	if ( empty( $cfg['all_projects_url'] ) && empty( $cfg['project_banner_html'] ) && empty( $cfg['ad_html'] ) ) {
		return;
	}
	echo '<style>.va-remote-footer img{max-width:100%;height:auto;display:block;border-radius:6px}</style>';
	echo '<div class="va-remote-footer" style="margin-top:20px;padding-top:14px;border-top:1px solid #dcdcde;">';
	if ( ! empty( $cfg['ad_html'] ) ) {
		echo '<div class="va-remote-ad" style="margin-bottom:12px;">' . wp_kses_post( $cfg['ad_html'] ) . '</div>';
	}
	if ( ! empty( $cfg['project_banner_html'] ) && trim( (string) $cfg['project_banner_html'] ) !== trim( (string) $cfg['ad_html'] ) ) {
		echo '<div class="va-remote-banner" style="margin-bottom:12px;">' . wp_kses_post( $cfg['project_banner_html'] ) . '</div>';
	}
	if ( ! empty( $cfg['all_projects_url'] ) ) {
		echo '<p><a class="button" href="' . esc_url( $cfg['all_projects_url'] ) . '" target="_blank" rel="noopener noreferrer">🔌 ' . esc_html( vahpp_t( 'Всі плагіни', 'All plugins' ) ) . '</a></p>';
	}
	echo '</div>';
}
