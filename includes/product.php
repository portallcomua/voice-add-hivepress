<?php
/**
 * Voice ADD for HivePress — частина, що працює з оголошеннями HivePress.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'admin_notices', function () {
	if ( ! post_type_exists( 'hp_listing' ) && current_user_can( 'manage_options' ) && did_action( 'init' ) ) {
		echo '<div class="notice notice-error"><p><strong>Voice ADD for HivePress:</strong> ' . esc_html( vahpp_t( 'потрібен активний плагін HivePress.', 'the HivePress plugin must be active.' ) ) . '</p></div>';
	}
} );

function vahpp_role_caps() {
	return array(
		'read'                  => true,
		'upload_files'          => true,
		'edit_posts'            => true,
		'edit_published_posts'  => true,
		'publish_posts'         => true,
	);
}

/* ---------------------------- ПОЛЯ ---------------------------- */
function vahpp_base_fields() {
	return array(
		array( 'key' => 'title', 'ua' => 'Заголовок', 'en' => 'Title', 'aliases' => array( 'назва', 'name', 'название', 'заголовок оголошення' ), 'kind' => 'text', 'tpl' => true,
			'ex' => array( 'Продаю велосипед', 'Selling a bike' ), 'desc' => array( 'Заголовок оголошення', 'Listing title' ) ),
		array( 'key' => 'category', 'ua' => 'Категорія', 'en' => 'Category', 'aliases' => array( 'категорії', 'categories', 'категория' ), 'kind' => 'list', 'join' => ', ', 'tpl' => true,
			'ex' => array( 'Транспорт > Велосипеди', 'Transport > Bikes' ), 'desc' => array( 'Категорія оголошення (вкладену — через «>»)', 'Listing category (nested with “>”)' ) ),
		array( 'key' => 'description', 'ua' => 'Опис', 'en' => 'Description', 'aliases' => array( 'описание', 'content', 'текст' ), 'kind' => 'text', 'tpl' => true,
			'ex' => array( 'Майже новий, мало їздили', 'Almost new, barely used' ), 'desc' => array( 'Текст оголошення', 'Listing text' ) ),
		array( 'key' => 'attribute', 'ua' => 'Атрибут', 'en' => 'Attribute', 'aliases' => array( 'атрибути', 'attributes' ), 'kind' => 'attr', 'tpl' => true,
			'ex' => array( 'Атрибут місто значення Київ', 'Attribute city value Kyiv' ), 'desc' => array( 'Скажіть «Атрибут», назву поля HivePress, слово «значення» і значення; можна повторювати', 'Say “Attribute”, the HivePress field name, the word “value” and the value; repeatable' ) ),
	);
}

/**
 * Атрибути, створені в HivePress (Оголошення → Атрибути).
 * Беремо готовий список із HivePress; якщо API недоступне — читаємо записи hp_listing_attribute.
 * Повертає: [ slug, label, tax (таксономія варіантів або ''), meta (ключ мета-поля) ].
 */
function vahpp_attribute_list() {
	static $cache = null;
	if ( null !== $cache ) {
		return $cache;
	}
	$cache = array();
	if ( function_exists( 'hivepress' ) && isset( hivepress()->attribute ) && method_exists( hivepress()->attribute, 'get_attributes' ) ) {
		foreach ( (array) hivepress()->attribute->get_attributes( 'listing' ) as $name => $a ) {
			$tax     = taxonomy_exists( 'hp_listing_' . $name ) ? 'hp_listing_' . $name : '';
			$cache[] = array( 'slug' => $name, 'label' => isset( $a['label'] ) ? $a['label'] : $name, 'tax' => $tax, 'meta' => 'hp_' . $name );
		}
		if ( $cache ) {
			return $cache;
		}
	}
	if ( post_type_exists( 'hp_listing_attribute' ) ) {
		$posts = get_posts( array( 'post_type' => 'hp_listing_attribute', 'post_status' => 'publish', 'numberposts' => 500, 'orderby' => 'menu_order', 'order' => 'ASC' ) );
		foreach ( $posts as $post ) {
			$base    = str_replace( '-', '_', sanitize_title( urldecode( $post->post_name ) ) );
			$tname   = substr( $base, 0, 21 );
			$tax     = taxonomy_exists( 'hp_listing_' . $tname ) ? 'hp_listing_' . $tname : '';
			$cache[] = array( 'slug' => $tax ? $tname : substr( $base, 0, 29 ), 'label' => $post->post_title, 'tax' => $tax, 'meta' => 'hp_' . substr( $base, 0, 29 ) );
		}
	}
	return $cache;
}

function vahpp_dynamic_fields() {
	return array(); // атрибути диктуються єдиним маяком «Атрибут»
}

/** Атрибути HivePress у форматі, спільному з ядром плагіна. */
function vahpp_attr_defs() {
	$out = array();
	foreach ( vahpp_attribute_list() as $a ) {
		$out[] = array( 'key' => 'attr:' . $a['slug'], 'slug' => $a['slug'], 'label' => $a['label'], 'tax' => $a['tax'], 'meta' => $a['meta'] );
	}
	return $out;
}

function vahpp_attr_by_key( $key ) {
	foreach ( vahpp_attr_defs() as $a ) {
		if ( $a['key'] === $key ) {
			return $a;
		}
	}
	return null;
}

/* ---------------------------- ІНСТРУКЦІЇ ---------------------------- */
function vahpp_extra_instructions() {
	$blocks = array();

	ob_start();
	$list = vahpp_attribute_list();
	if ( $list ) {
		echo '<table class="va-table"><thead><tr><th>' . esc_html( vahpp_t( 'Скажіть', 'Say' ) ) . '</th><th>' . esc_html( vahpp_t( 'Тип', 'Type' ) ) . '</th><th>' . esc_html( vahpp_t( 'Варіанти у вашому HivePress', 'Options in your HivePress' ) ) . '</th></tr></thead><tbody>';
		foreach ( $list as $a ) {
			$t = $a['tax'] ? get_terms( array( 'taxonomy' => $a['tax'], 'hide_empty' => false, 'number' => 30, 'fields' => 'names' ) ) : array();
			$t = is_wp_error( $t ) ? array() : $t;
			echo '<tr><td><b>' . esc_html( vahpp_t( 'Атрибут ', 'Attribute ' ) . $a['label'] ) . '</b><br><span class="va-muted">' . esc_html( vahpp_t( 'значення ', 'value ' ) ) . '…</span></td><td>' . esc_html( $a['tax'] ? vahpp_t( 'вибір', 'choice' ) : vahpp_t( 'текст / число', 'text / number' ) ) . '</td><td>' . ( $t ? esc_html( implode( ', ', $t ) ) : '<span class="va-muted">—</span>' ) . '</td></tr>';
		}
		echo '</tbody></table>';
	} else {
		echo '<p>' . esc_html( vahpp_t( 'Атрибути HivePress не знайдено (Оголошення → Атрибути). Доступні лише базові поля.', 'No HivePress attributes found (Listings → Attributes). Only the basic fields are available.' ) ) . '</p>';
	}
	echo '<p>' . esc_html( vahpp_t( 'Атрибути спочатку створює адміністратор у HivePress (Оголошення → Атрибути) — вони автоматично з’являються в цій інструкції та працюють як маяки: «Місто Київ» = «Атрибут місто значення Київ». Нові значення (варіанти вибору), категорії створюються автоматично.', 'Attributes are first created by the administrator in HivePress (Listings → Attributes) — they appear in these instructions automatically and work as beacons: “City Kyiv” = “Attribute city value Kyiv”. New option values and categories are created automatically.' ) ) . '</p><p>' . esc_html( vahpp_t( 'Як диктувати:', 'How to dictate:' ) ) . '</p><pre class="va-pre">' . esc_html( vahpp_t( 'Атрибут місто значення Київ Атрибут стан значення новий', 'Attribute city value Kyiv Attribute condition value new' ) ) . '</pre>';
	$blocks[] = array( 'id' => 'va_i_attrs', 'title' => vahpp_t( 'Атрибути оголошень (з HivePress)', 'Listing attributes (from HivePress)' ), 'html' => ob_get_clean() );

	ob_start();
	$cats = taxonomy_exists( 'hp_listing_category' ) ? get_terms( array( 'taxonomy' => 'hp_listing_category', 'hide_empty' => false, 'number' => 60, 'fields' => 'names' ) ) : array();
	if ( $cats && ! is_wp_error( $cats ) ) {
		echo '<p>' . esc_html( implode( ' · ', $cats ) ) . '</p>';
	} else {
		echo '<p>' . esc_html( vahpp_t( 'Категорій ще немає — нові створюються автоматично.', 'No categories yet — new ones are created automatically.' ) ) . '</p>';
	}
	$blocks[] = array( 'id' => 'va_i_cats', 'title' => vahpp_t( 'Ваші категорії', 'Your categories' ), 'html' => ob_get_clean() );

	return $blocks;
}

/* ---------------------------- SKU / АРТИКУЛ, КОРИСТУВАЧ & CSV ---------------------------- */
/** Знаходить атрибут HivePress, який відповідає за артикул (SKU). */
function vahpp_find_sku_attr() {
	$candidates = array( 'sku', 'artikul', 'articul', 'article', 'vendor_code', 'артикул', 'код', 'код товару' );
	foreach ( vahpp_attr_defs() as $a ) {
		$sn = vahpp_norm( $a['slug'] );
		$ln = vahpp_norm( $a['label'] );
		if ( in_array( $sn, $candidates, true ) || in_array( $ln, $candidates, true ) ) {
			return $a;
		}
	}
	return null;
}

function vahpp_get_listing_sku( $pid ) {
	$sku_attr = vahpp_find_sku_attr();
	if ( $sku_attr ) {
		$v = $sku_attr['tax'] ? vahpp_term_names_csv( $pid, $sku_attr['tax'] ) : (string) get_post_meta( $pid, $sku_attr['meta'], true );
		if ( '' !== trim( $v ) ) {
			return trim( $v );
		}
	}
	foreach ( array( 'hp_sku', '_sku', 'hp_artikul', 'hp_articul', 'hp_article', 'sku' ) as $mk ) {
		$v = trim( (string) get_post_meta( $pid, $mk, true ) );
		if ( '' !== $v ) {
			return $v;
		}
	}
	return '';
}

function vahpp_save_listing_sku( $pid, $sku ) {
	$sku = sanitize_text_field( trim( (string) $sku ) );
	if ( '' === $sku ) {
		return;
	}
	$sku_attr = vahpp_find_sku_attr();
	if ( $sku_attr ) {
		if ( $sku_attr['tax'] ) {
			$tids = vahpp_term_ids( array( $sku ), $sku_attr['tax'] );
			if ( $tids ) {
				wp_set_object_terms( $pid, $tids, $sku_attr['tax'] );
			}
		} else {
			update_post_meta( $pid, $sku_attr['meta'], $sku );
		}
	} else {
		update_post_meta( $pid, 'hp_sku', $sku );
	}
}

function vahpp_find_listing_by_sku( $sku ) {
	$sku = sanitize_text_field( trim( (string) $sku ) );
	if ( '' === $sku || ! post_type_exists( 'hp_listing' ) ) {
		return 0;
	}
	$statuses = array( 'publish', 'draft', 'pending', 'private' );
	$sku_attr = vahpp_find_sku_attr();
	if ( $sku_attr && ! empty( $sku_attr['tax'] ) && taxonomy_exists( $sku_attr['tax'] ) ) {
		$ids = get_posts( array(
			'post_type'        => 'hp_listing',
			'post_status'      => $statuses,
			'posts_per_page'   => 1,
			'fields'           => 'ids',
			'suppress_filters' => true,
			'no_found_rows'    => true,
			'tax_query'        => array(
				array(
					'taxonomy' => $sku_attr['tax'],
					'field'    => 'name',
					'terms'    => $sku,
				),
			),
		) );
		if ( ! empty( $ids ) ) {
			return (int) $ids[0];
		}
	}
	$keys = array( 'hp_sku', '_sku', 'hp_artikul', 'hp_articul', 'hp_article', 'sku' );
	if ( $sku_attr && ! empty( $sku_attr['meta'] ) ) {
		array_unshift( $keys, $sku_attr['meta'] );
		$keys = array_values( array_unique( $keys ) );
	}
	$mq = array( 'relation' => 'OR' );
	foreach ( $keys as $mk ) {
		$mq[] = array( 'key' => $mk, 'value' => $sku, 'compare' => '=' );
	}
	$ids = get_posts( array(
		'post_type'        => 'hp_listing',
		'post_status'      => $statuses,
		'posts_per_page'   => 1,
		'fields'           => 'ids',
		'suppress_filters' => true,
		'no_found_rows'    => true,
		'meta_query'       => $mq,
	) );
	return ! empty( $ids ) ? (int) $ids[0] : 0;
}

function vahpp_extract_sku_from_data( array $d ) {
	if ( isset( $d['__sku'] ) && '' !== trim( (string) $d['__sku'] ) ) {
		return trim( (string) $d['__sku'] );
	}
	$sku_attr = vahpp_find_sku_attr();
	if ( $sku_attr && isset( $d[ $sku_attr['key'] ] ) && '' !== trim( (string) $d[ $sku_attr['key'] ] ) ) {
		return trim( (string) $d[ $sku_attr['key'] ] );
	}
	foreach ( $d as $k => $v ) {
		if ( 0 === strpos( $k, 'attr:' ) && '' !== trim( (string) $v ) && preg_match( '/(sku|artik|artic|артикул)/iu', $k ) ) {
			return trim( (string) $v );
		}
	}
	return '';
}

/**
 * Знаходить існуючого користувача WordPress за ID, email, user_login, user_nicename або display_name.
 * Використовується для колонки «Користувач» (__author) — НЕ перетинається з атрибутом «Автор книги».
 */
function vahpp_resolve_user_id( $value ) {
	static $cache = array();
	$raw          = trim( (string) $value );
	if ( '' === $raw ) {
		return 0;
	}
	$ck = strtolower( $raw );
	if ( isset( $cache[ $ck ] ) ) {
		return $cache[ $ck ];
	}
	$uid = 0;
	if ( ctype_digit( $raw ) ) {
		$u = get_user_by( 'id', absint( $raw ) );
		if ( $u ) {
			$uid = (int) $u->ID;
		}
	}
	if ( ! $uid && is_email( $raw ) ) {
		$u = get_user_by( 'email', $raw );
		if ( $u ) {
			$uid = (int) $u->ID;
		}
	}
	if ( ! $uid ) {
		$u = get_user_by( 'login', $raw );
		if ( $u ) {
			$uid = (int) $u->ID;
		}
	}
	if ( ! $uid ) {
		$slug = sanitize_title( $raw );
		if ( '' !== $slug ) {
			$u = get_user_by( 'slug', $slug );
			if ( $u ) {
				$uid = (int) $u->ID;
			}
		}
	}
	if ( ! $uid ) {
		global $wpdb;
		$lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( $raw, 'UTF-8' ) : strtolower( $raw );
		$found = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->users} WHERE LOWER(display_name) = %s LIMIT 1",
				$lower
			)
		);
		if ( $found > 0 ) {
			$uid = $found;
		}
	}
	$cache[ $ck ] = $uid;
	return $uid;
}

/** Повертає ID профілю продавця HivePress (hp_vendor) для користувача WordPress, якщо він існує. */
function vahpp_find_vendor_post_id( $user_id ) {
	static $vcache = array();
	$user_id       = absint( $user_id );
	if ( ! $user_id || ! post_type_exists( 'hp_vendor' ) ) {
		return 0;
	}
	if ( isset( $vcache[ $user_id ] ) ) {
		return $vcache[ $user_id ];
	}
	$ids = get_posts( array(
		'post_type'        => 'hp_vendor',
		'post_status'      => array( 'publish', 'draft', 'pending' ),
		'author'           => $user_id,
		'posts_per_page'   => 1,
		'fields'           => 'ids',
		'suppress_filters' => true,
		'no_found_rows'    => true,
	) );
	$vcache[ $user_id ] = ! empty( $ids ) ? (int) $ids[0] : 0;
	return $vcache[ $user_id ];
}

function vahpp_format_listing_author( $author_id ) {
	static $acache = array();
	$author_id     = absint( $author_id );
	if ( ! $author_id ) {
		return '';
	}
	if ( isset( $acache[ $author_id ] ) ) {
		return $acache[ $author_id ];
	}
	$u                    = get_userdata( $author_id );
	$acache[ $author_id ] = $u ? (string) $u->user_login : '';
	return $acache[ $author_id ];
}

function vahpp_csv_columns() {
	$cols     = array();
	$cols[]   = array( 'ID', '__id' );
	$sku_attr = vahpp_find_sku_attr();
	if ( ! $sku_attr ) {
		$cols[] = array( vahpp_t( 'Артикул', 'SKU' ), '__sku' );
	}
	$cols[] = array( vahpp_t( 'Користувач', 'User' ), '__author' );
	foreach ( array( 'title', 'category', 'description' ) as $k ) {
		$cols[] = array( vahpp_label( vahpp_field_def( $k ) ), $k );
	}
	foreach ( vahpp_attr_defs() as $a ) {
		$cols[] = array( vahpp_t( 'Атрибут ', 'Attribute ' ) . $a['label'], $a['key'] );
	}
	$cols[] = array( 'Images', '__images' );
	return $cols;
}

/** Опис усіх цільових полів для інтерактивного аналізу та підстановки колонок CSV. */
function vahpp_csv_target_defs() {
	$sku_attr = vahpp_find_sku_attr();
	$sku_key  = $sku_attr ? $sku_attr['key'] : '__sku';
	$out      = array();
	$out[]    = array(
		'key'     => '__id',
		'label'   => vahpp_t( 'ID оголошення (для оновлення за ID)', 'Listing ID (for ID update)' ),
		'aliases' => array( 'id', 'listing id', 'post id', 'айді', 'ід' ),
	);
	$out[]    = array(
		'key'     => $sku_key,
		'label'   => $sku_attr
			? ( vahpp_t( 'Атрибут ', 'Attribute ' ) . $sku_attr['label'] . ' (SKU)' )
			: vahpp_t( 'Артикул (SKU)', 'SKU' ),
		'aliases' => array( 'sku', 'артикул', 'artikul', 'articul', 'article', 'vendor code', 'product code', 'код', 'код товару' ),
	);
	$out[]    = array(
		'key'     => '__author',
		'label'   => vahpp_t( 'Користувач (прив’язка до WP-користувача)', 'User (bind to WP user)' ),
		'aliases' => array(
			'користувач', 'ористувач', 'пользователь', 'user', 'wp user', 'wp_user',
			'post_author', 'author_id', 'user_id', 'user_login', 'user_email',
			'власник', 'owner', 'автор оголошення', 'автор запису',
		),
	);
	foreach ( array( 'title', 'category', 'description' ) as $k ) {
		$d = vahpp_field_def( $k );
		if ( ! $d ) {
			continue;
		}
		$al = array( $d['ua'], $d['en'] );
		if ( ! empty( $d['aliases'] ) ) {
			$al = array_merge( $al, $d['aliases'] );
		}
		$out[] = array(
			'key'     => $k,
			'label'   => vahpp_label( $d ),
			'aliases' => array_values( array_unique( array_filter( array_map( 'vahpp_norm', $al ) ) ) ),
		);
	}
	foreach ( vahpp_attr_defs() as $a ) {
		if ( $sku_attr && $a['key'] === $sku_attr['key'] ) {
			continue;
		}
		$out[] = array(
			'key'     => $a['key'],
			'label'   => vahpp_t( 'Атрибут ', 'Attribute ' ) . $a['label'],
			'aliases' => array_values( array_unique( array_filter( array(
				vahpp_norm( 'Атрибут ' . $a['label'] ),
				vahpp_norm( 'Attribute ' . $a['label'] ),
				vahpp_norm( $a['label'] ),
				vahpp_norm( $a['slug'] ),
			) ) ) ),
		);
	}
	$out[] = array(
		'key'     => '__images',
		'label'   => vahpp_t( 'Зображення / Фото (Images URLs)', 'Images (URLs)' ),
		'aliases' => array( 'images', 'image', 'фото', 'зображення', 'картинки', 'pictures', 'img', 'фотографії' ),
	);
	return $out;
}

function vahpp_csv_extra_aliases() {
	$sku_attr = vahpp_find_sku_attr();
	$sku_key  = $sku_attr ? $sku_attr['key'] : '__sku';
	$m        = array(
		'id'                => '__id',
		'listing id'        => '__id',
		'post id'           => '__id',
		'айді'              => '__id',
		'ід'                => '__id',
		'sku'               => $sku_key,
		'артикул'           => $sku_key,
		'artikul'           => $sku_key,
		'articul'           => $sku_key,
		'article'           => $sku_key,
		'vendor code'       => $sku_key,
		'product code'      => $sku_key,
		'код'               => $sku_key,
		'код товару'        => $sku_key,
		'користувач'        => '__author',
		'ористувач'         => '__author',
		'пользователь'      => '__author',
		'user'              => '__author',
		'wp user'           => '__author',
		'wp_user'           => '__author',
		'post_author'       => '__author',
		'author_id'         => '__author',
		'user_id'           => '__author',
		'user_login'        => '__author',
		'user_email'        => '__author',
		'власник'           => '__author',
		'owner'             => '__author',
		'автор оголошення'  => '__author',
		'автор запису'      => '__author',
		'images'            => '__images',
		'image'             => '__images',
		'фото'              => '__images',
		'зображення'        => '__images',
		'картинки'          => '__images',
		'pictures'          => '__images',
		'img'               => '__images',
		'фотографії'        => '__images',
	);
	$reserved = array_keys( vahpp_field_map() );
	foreach ( vahpp_attr_defs() as $a ) {
		$m[ vahpp_norm( 'Атрибут ' . $a['label'] ) ]   = $a['key'];
		$m[ vahpp_norm( 'Attribute ' . $a['label'] ) ] = $a['key'];
		$plain  = vahpp_norm( $a['label'] );
		if ( '' !== $plain && ! isset( $m[ $plain ] ) && ! in_array( $plain, $reserved, true ) ) {
			$m[ $plain ] = $a['key'];
		}
		$slug_n = vahpp_norm( $a['slug'] );
		if ( '' !== $slug_n && ! isset( $m[ $slug_n ] ) && ! in_array( $slug_n, $reserved, true ) ) {
			$m[ $slug_n ] = $a['key'];
		}
	}
	return $m;
}

function vahpp_csv_example_rows( $cols ) {
	$u  = wp_get_current_user();
	$ex = array(
		'__id'        => '',
		'__sku'       => 'HP-1001',
		'__author'    => ( $u && ! empty( $u->user_login ) ) ? $u->user_login : 'admin',
		'title'       => 'Продаю велосипед',
		'category'    => 'Транспорт > Велосипеди',
		'description' => 'Майже новий',
		'__images'    => 'https://example.com/photo1.jpg',
	);
	$sku_attr = vahpp_find_sku_attr();
	if ( $sku_attr ) {
		$ex[ $sku_attr['key'] ] = 'HP-1001';
	}
	$row = array();
	foreach ( $cols as $c ) {
		$row[] = isset( $ex[ $c[1] ] ) ? $ex[ $c[1] ] : '';
	}
	return array( $row );
}

function vahpp_term_names_csv( $pid, $tax ) {
	if ( ! $tax || ! taxonomy_exists( $tax ) ) {
		return '';
	}
	$terms = wp_get_object_terms( $pid, $tax, array( 'fields' => 'names' ) );
	if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
		return '';
	}
	return implode( ', ', $terms );
}

function vahpp_listing_image_urls( $pid ) {
	$urls = array();
	if ( has_post_thumbnail( $pid ) ) {
		$u = get_the_post_thumbnail_url( $pid, 'full' );
		if ( $u ) {
			$urls[] = $u;
		}
	}
	$hp_imgs = get_post_meta( $pid, 'hp_images', true );
	if ( is_array( $hp_imgs ) ) {
		foreach ( $hp_imgs as $aid ) {
			$u = wp_get_attachment_url( (int) $aid );
			if ( $u ) {
				$urls[] = $u;
			}
		}
	}
	$children = get_posts( array(
		'post_type'      => 'attachment',
		'post_mime_type' => 'image',
		'post_parent'    => $pid,
		'post_status'    => 'inherit',
		'numberposts'    => 20,
		'orderby'        => 'meta_value_num menu_order ID',
		'meta_key'       => 'hp_sort_order',
		'order'          => 'ASC',
	) );
	if ( is_array( $children ) ) {
		foreach ( $children as $att ) {
			$u = wp_get_attachment_url( $att->ID );
			if ( $u ) {
				$urls[] = $u;
			}
		}
	}
	return array_values( array_unique( array_filter( $urls ) ) );
}

function vahpp_count_export_listings() {
	global $wpdb;
	if ( ! post_type_exists( 'hp_listing' ) ) {
		return 0;
	}
	return (int) $wpdb->get_var(
		"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'hp_listing' AND post_status IN ('publish','draft','pending')"
	);
}

function vahpp_export_row_for_post( $post, $cols, $attrs = null ) {
	if ( null === $attrs ) {
		$attrs = vahpp_attr_defs();
	}
	$vals = array(
		'__id'        => (string) $post->ID,
		'__sku'       => vahpp_get_listing_sku( $post->ID ),
		'__author'    => vahpp_format_listing_author( $post->post_author ),
		'title'       => $post->post_title,
		'category'    => vahpp_term_names_csv( $post->ID, 'hp_listing_category' ),
		'description' => $post->post_content,
		'__images'    => implode( ', ', vahpp_listing_image_urls( $post->ID ) ),
	);
	foreach ( $attrs as $a ) {
		$vals[ $a['key'] ] = $a['tax'] ? vahpp_term_names_csv( $post->ID, $a['tax'] ) : (string) get_post_meta( $post->ID, $a['meta'], true );
	}
	$row = array();
	foreach ( $cols as $c ) {
		$v     = isset( $vals[ $c[1] ] ) ? $vals[ $c[1] ] : '';
		$row[] = is_string( $v ) && preg_match( '/^[=+\-@]/', $v ) ? "'" . $v : $v;
	}
	return $row;
}

function vahpp_csv_export_rows( $cols, $limit = -1, $offset = 0 ) {
	$rows  = array();
	$attrs = vahpp_attr_defs();
	$args  = array(
		'post_type'        => 'hp_listing',
		'post_status'      => array( 'publish', 'draft', 'pending' ),
		'posts_per_page'   => (int) $limit,
		'offset'           => max( 0, (int) $offset ),
		'orderby'          => 'ID',
		'order'            => 'DESC',
		'no_found_rows'    => true,
		'suppress_filters' => true,
	);
	$posts = get_posts( $args );
	foreach ( $posts as $post ) {
		$rows[] = vahpp_export_row_for_post( $post, $cols, $attrs );
	}
	return $rows;
}

function vahpp_apply_listing_fields( $pid, $d, $custom = array() ) {
	$warn = array();
	// Категорії
	if ( ! empty( $d['category'] ) && taxonomy_exists( 'hp_listing_category' ) ) {
		$tids = array();
		foreach ( array_filter( array_map( 'trim', explode( ',', $d['category'] ) ) ) as $path ) {
			$t = vahpp_term_path( $path, 'hp_listing_category' );
			if ( $t ) {
				$tids[] = $t;
			}
		}
		if ( $tids ) {
			wp_set_object_terms( $pid, $tids, 'hp_listing_category' );
		}
	}

	// Артикул (якщо переданий окремою колонкою __sku)
	if ( ! empty( $d['__sku'] ) ) {
		vahpp_save_listing_sku( $pid, $d['__sku'] );
	}

	// Атрибути зі слів диктовки → поля HivePress
	foreach ( (array) $custom as $cname => $cval ) {
		$ck = vahpp_resolve_attr( $cname );
		if ( $ck ) {
			$d[ $ck ] = isset( $d[ $ck ] ) ? $d[ $ck ] . ', ' . $cval : $cval;
		} else {
			$warn[] = vahpp_t( 'Атрибут не знайдено в HivePress: ', 'Attribute not found in HivePress: ' ) . $cname;
		}
	}

	// Атрибути HivePress
	foreach ( $d as $k => $v ) {
		if ( 0 !== strpos( $k, 'attr:' ) ) {
			continue;
		}
		$a = vahpp_attr_by_key( $k );
		if ( ! $a ) {
			continue;
		}
		if ( $a['tax'] ) {
			$names = array_filter( array_map( 'trim', preg_split( '/[,;]+/u', $v ) ) );
			$tids  = vahpp_term_ids( $names, $a['tax'] );
			if ( $tids ) {
				wp_set_object_terms( $pid, $tids, $a['tax'] );
			}
		} else {
			update_post_meta( $pid, $a['meta'], sanitize_text_field( $v ) );
		}
	}
	return $warn;
}

function vahpp_resolve_or_sideload_images( $pid, $urls ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$ids = array();
	foreach ( array_slice( (array) $urls, 0, 10 ) as $url ) {
		$url = esc_url_raw( trim( $url ) );
		if ( ! $url ) {
			continue;
		}
		$existing = attachment_url_to_postid( $url );
		if ( $existing > 0 ) {
			$ids[] = (int) $existing;
			continue;
		}
		$id = media_sideload_image( $url, $pid, null, 'id' );
		if ( ! is_wp_error( $id ) && $id ) {
			$ids[] = (int) $id;
		}
	}
	return $ids;
}

/* ---------------------------- СТВОРЕННЯ ТА ОНОВЛЕННЯ ОГОЛОШЕННЯ ---------------------------- */
function vahpp_create_item( $p, $imgs = array(), $urls = array() ) {
	if ( ! post_type_exists( 'hp_listing' ) ) {
		return new WP_Error( 'hp', vahpp_t( 'HivePress не активний', 'HivePress is not active' ) );
	}
	$d = $p['data'];
	if ( empty( $d['title'] ) ) {
		return new WP_Error( 'title', vahpp_t( 'Вкажіть заголовок (маяк «Заголовок»)', 'Enter the title (beacon “Title”)' ) );
	}

	$author_warn = array();
	$author_id   = get_current_user_id();
	if ( isset( $d['__author'] ) && '' !== trim( (string) $d['__author'] ) ) {
		$resolved = vahpp_resolve_user_id( $d['__author'] );
		if ( $resolved > 0 ) {
			$author_id = $resolved;
		} else {
			$author_warn[] = vahpp_t( 'Користувача не знайдено (призначено поточного): ', 'User not found (assigned current): ' ) . sanitize_text_field( $d['__author'] );
		}
	}

	$post_arr = array(
		'post_type'    => 'hp_listing',
		'post_title'   => sanitize_text_field( $d['title'] ),
		'post_content' => isset( $d['description'] ) ? wp_kses_post( $d['description'] ) : '',
		'post_status'  => '1' === get_option( 'vahp_draft', '0' ) ? 'draft' : 'publish',
		'post_author'  => $author_id,
	);
	$vendor_id = vahpp_find_vendor_post_id( $author_id );
	if ( $vendor_id > 0 ) {
		$post_arr['post_parent'] = $vendor_id;
	}

	$pid = wp_insert_post( $post_arr, true );
	if ( is_wp_error( $pid ) || ! $pid ) {
		return new WP_Error( 'save', vahpp_t( 'Не вдалося створити оголошення', 'Could not create the listing' ) );
	}

	$warn = array_merge( $author_warn, vahpp_apply_listing_fields( $pid, $d, isset( $p['custom'] ) ? $p['custom'] : array() ) );

	// Фото
	$aids = array_merge( vahpp_save_images( $pid, $imgs ), vahpp_resolve_or_sideload_images( $pid, $urls ) );
	if ( $aids ) {
		set_post_thumbnail( $pid, $aids[0] );
		foreach ( $aids as $i => $aid ) {
			update_post_meta( $aid, 'hp_sort_order', $i + 1 );
		}
	}

	return array( 'id' => $pid, 'title' => get_the_title( $pid ), 'edit' => get_edit_post_link( $pid, 'raw' ), 'variations' => 0, 'warnings' => $warn );
}

function vahpp_update_item( $pid, $p, $urls = array() ) {
	if ( ! post_type_exists( 'hp_listing' ) ) {
		return new WP_Error( 'hp', vahpp_t( 'HivePress не активний', 'HivePress is not active' ) );
	}
	$pid  = absint( $pid );
	$post = $pid ? get_post( $pid ) : null;
	if ( ! $post || 'hp_listing' !== $post->post_type || 'trash' === $post->post_status ) {
		return new WP_Error( 'not_found', vahpp_t( 'Оголошення не знайдено', 'Listing not found' ) );
	}
	$d           = $p['data'];
	$update_arr  = array( 'ID' => $pid );
	$need_post   = false;
	$author_warn = array();
	if ( ! empty( $d['title'] ) ) {
		$update_arr['post_title'] = sanitize_text_field( $d['title'] );
		$need_post                = true;
	}
	if ( isset( $d['description'] ) && '' !== $d['description'] ) {
		$update_arr['post_content'] = wp_kses_post( $d['description'] );
		$need_post                  = true;
	}
	if ( isset( $d['__author'] ) && '' !== trim( (string) $d['__author'] ) ) {
		$resolved = vahpp_resolve_user_id( $d['__author'] );
		if ( $resolved > 0 ) {
			if ( (int) $post->post_author !== $resolved ) {
				$update_arr['post_author'] = $resolved;
				$need_post                 = true;
			}
			$vendor_id = vahpp_find_vendor_post_id( $resolved );
			if ( $vendor_id > 0 && (int) $post->post_parent !== $vendor_id ) {
				$update_arr['post_parent'] = $vendor_id;
				$need_post                 = true;
			}
		} else {
			$author_warn[] = vahpp_t( 'Користувача не знайдено (автора збережено): ', 'User not found (author kept): ' ) . sanitize_text_field( $d['__author'] );
		}
	}
	if ( $need_post ) {
		$upd = wp_update_post( $update_arr, true );
		if ( is_wp_error( $upd ) ) {
			return $upd;
		}
	}

	$warn = array_merge( $author_warn, vahpp_apply_listing_fields( $pid, $d, isset( $p['custom'] ) ? $p['custom'] : array() ) );

	// Оновлюємо фото лише якщо передані нові посилання, які відрізняються від поточних
	if ( ! empty( $urls ) ) {
		$cur_urls = vahpp_listing_image_urls( $pid );
		$norm_in  = array_values( array_filter( array_map( 'esc_url_raw', $urls ) ) );
		if ( $norm_in && $norm_in !== $cur_urls ) {
			$aids = vahpp_resolve_or_sideload_images( $pid, $norm_in );
			if ( $aids ) {
				set_post_thumbnail( $pid, $aids[0] );
				foreach ( $aids as $i => $aid ) {
					update_post_meta( $aid, 'hp_sort_order', $i + 1 );
				}
			}
		}
	}

	return array( 'id' => $pid, 'title' => get_the_title( $pid ), 'edit' => get_edit_post_link( $pid, 'raw' ), 'updated' => true, 'warnings' => $warn );
}
