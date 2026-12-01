<?php
/**
 * POST /wp-json/pps/v1/quote — receives the React quote form.
 *
 * Mail goes through wp_mail(), which the WP Mail SMTP plugin routes through the
 * client's Microsoft 365 mailbox (smtp.office365.com:587, configured in
 * WP Admin → WP Mail SMTP; the password is entered there, never in code).
 * The form only shows success when wp_mail() actually accepted the message.
 *
 * Every valid request is also saved as a "Quote Request" in WP Admin (pps_lead),
 * so no lead is lost if email delivery fails.
 *
 * Spam protection: honeypot field, minimum fill time, per-IP rate limit.
 */

function pps_register_quote_route() {
  register_rest_route('pps/v1', '/quote', array(
    'methods'             => 'POST',
    'callback'            => 'pps_handle_quote',
    'permission_callback' => '__return_true',
  ));
}
add_action('rest_api_init', 'pps_register_quote_route');

function pps_handle_quote(WP_REST_Request $request) {
  $p = $request->get_json_params() ?: $request->get_body_params();

  // Honeypot + timing: bots fill hidden fields and submit instantly. Pretend success.
  $elapsed = time() - (int) ($p['started_at'] ?? 0) / 1000;
  if (!empty($p['website']) || $elapsed < 3) {
    return new WP_REST_Response(array('ok' => true), 200);
  }

  $ip_key = 'pps_quote_' . md5($_SERVER['REMOTE_ADDR'] ?? '');
  $count  = (int) get_transient($ip_key);
  if ($count >= 5) {
    return pps_quote_error('Too many requests. Please call us instead.', 429);
  }

  $types    = pps_property_types();
  $services = pps_services();
  $data     = array(
    'name'          => sanitize_text_field($p['name'] ?? ''),
    'company'       => sanitize_text_field($p['company'] ?? ''),
    'email'         => sanitize_email($p['email'] ?? ''),
    'phone'         => sanitize_text_field($p['phone'] ?? ''),
    'location'      => sanitize_text_field($p['location'] ?? ''),
    'property_type' => $types[$p['property_type'] ?? ''] ?? '',
    'service'       => isset($services[$p['service'] ?? '']) ? $services[$p['service']]['name'] : (($p['service'] ?? '') === 'other' ? 'Not sure / Other' : ''),
    'details'       => sanitize_textarea_field($p['details'] ?? ''),
    'consent'       => !empty($p['consent']),
    'sms_consent'   => !empty($p['sms_consent']),
    'page'          => esc_url_raw($p['page'] ?? ''),
  );

  $errors = array();
  if (!$data['name']) $errors['name'] = 'Please enter your name.';
  if (!is_email($data['email'])) $errors['email'] = 'Please enter a valid email.';
  if (strlen(preg_replace('/\D/', '', $data['phone'])) < 10) $errors['phone'] = 'Please enter a valid phone number.';
  if (!$data['location']) $errors['location'] = 'Please enter the project location.';
  if (!$data['details']) $errors['details'] = 'Please describe the painting work.';
  if (!$data['consent']) $errors['consent'] = 'Please agree to be contacted.';
  if ($errors) {
    return new WP_REST_Response(array('ok' => false, 'errors' => $errors), 422);
  }

  $biz  = pps_business();
  $rows = array(
    'Name'             => $data['name'],
    'Company/Property' => $data['company'],
    'Email'            => $data['email'],
    'Phone'            => $data['phone'],
    'Project Location' => $data['location'],
    'Property Type'    => $data['property_type'],
    'Service Needed'   => $data['service'],
    'Project Details'  => $data['details'],
    'SMS Opt-in'       => $data['sms_consent'] ? 'Yes — agreed to service-related text messages' : 'No',
    'Sent from'        => $data['page'],
  );
  $body = '';
  foreach (array_filter($rows) as $label => $value) {
    $body .= "{$label}: {$value}\n";
  }

  $subject = 'New quote request: ' . ($data['service'] ?: 'Painting project') . " — {$data['name']}";

  // Backup copy in WP Admin before sending, so the lead survives a mail failure.
  $lead_id = wp_insert_post(array(
    'post_type'    => 'pps_lead',
    'post_status'  => 'private',
    'post_title'   => $data['name'] . ($data['company'] ? " — {$data['company']}" : ''),
    'post_content' => $body,
  ));
  if ($lead_id && !is_wp_error($lead_id)) {
    foreach (array('email', 'phone', 'location', 'property_type', 'service', 'company', 'page') as $key) {
      update_post_meta($lead_id, "pps_{$key}", $data[$key]);
    }
    // SMS consent record (who, which number, when, from which page) for A2P 10DLC compliance.
    update_post_meta($lead_id, 'pps_sms_consent', $data['sms_consent'] ? 'yes' : 'no');
    if ($data['sms_consent']) {
      update_post_meta($lead_id, 'pps_sms_consent_at', current_time('mysql', true) . ' UTC');
    }
  }

  $sent = wp_mail($biz['leads_to'], $subject, $body, array("Reply-To: {$data['name']} <{$data['email']}>"));

  if ($lead_id && !is_wp_error($lead_id)) {
    update_post_meta($lead_id, 'pps_mail_status', $sent ? 'sent' : 'failed');
  }

  if (!$sent) {
    return pps_quote_error("We couldn't send your request. Please call {$biz['phone']} or email {$biz['email']}.", 500);
  }

  set_transient($ip_key, $count + 1, 10 * MINUTE_IN_SECONDS);

  // Receipt for the requester.
  wp_mail(
    $data['email'],
    'We received your request — Pro Painting Services',
    "Hi {$data['name']},\n\nThank you. Your request has been sent to Pro Painting Services. Our team will review it and contact you to discuss next steps.\n\nFor anything else, call {$biz['phone']} or reply to {$biz['email']}.\n\n— Pro Painting Services",
    array("Reply-To: Pro Painting Services <{$biz['email']}>")
  );

  return new WP_REST_Response(array('ok' => true), 200);
}

function pps_quote_error($message, $status) {
  return new WP_REST_Response(array('ok' => false, 'message' => $message), $status);
}

/* ---------- Quote Requests in WP Admin (lead backup) ---------- */

function pps_register_leads() {
  register_post_type('pps_lead', array(
    'labels'          => array(
      'name'          => 'Quote Requests',
      'singular_name' => 'Quote Request',
      'edit_item'     => 'Quote Request',
      'search_items'  => 'Search Quote Requests',
      'not_found'     => 'No quote requests yet.',
    ),
    'public'          => false,
    'show_ui'         => true,
    'menu_icon'       => 'dashicons-email-alt',
    'menu_position'   => 26,
    'supports'        => array('title'),
    'capability_type' => 'post',
    'capabilities'    => array('create_posts' => 'do_not_allow'), // only the website form creates them
    'map_meta_cap'    => true,
  ));
}
add_action('init', 'pps_register_leads');

function pps_lead_columns($columns) {
  return array(
    'cb'         => $columns['cb'],
    'title'      => 'Name / Company',
    'pps_email'  => 'Email',
    'pps_phone'  => 'Phone',
    'pps_service'=> 'Service',
    'pps_sms'    => 'SMS opt-in',
    'pps_mail'   => 'Email delivery',
    'date'       => 'Received',
  );
}
add_filter('manage_pps_lead_posts_columns', 'pps_lead_columns');

function pps_lead_column_value($column, $post_id) {
  switch ($column) {
    case 'pps_email':
      $email = get_post_meta($post_id, 'pps_email', true);
      printf('<a href="mailto:%1$s">%1$s</a>', esc_attr($email));
      break;
    case 'pps_phone':
      echo esc_html(get_post_meta($post_id, 'pps_phone', true));
      break;
    case 'pps_service':
      echo esc_html(get_post_meta($post_id, 'pps_service', true) ?: '—');
      break;
    case 'pps_sms':
      echo get_post_meta($post_id, 'pps_sms_consent', true) === 'yes' ? 'Yes' : 'No';
      break;
    case 'pps_mail':
      $status = get_post_meta($post_id, 'pps_mail_status', true);
      echo $status === 'sent'
        ? '<span style="color:#008a20">Sent</span>'
        : '<strong style="color:#d63638">Not sent — follow up manually</strong>';
      break;
  }
}
add_action('manage_pps_lead_posts_custom_column', 'pps_lead_column_value', 10, 2);

/** Read-only details box on the Quote Request screen. */
function pps_lead_meta_box() {
  add_meta_box('pps_lead_details', 'Request Details', function ($post) {
    echo '<pre style="white-space:pre-wrap;font:14px/1.6 -apple-system,sans-serif;margin:0">' . esc_html($post->post_content) . '</pre>';
  }, 'pps_lead', 'normal', 'high');
}
add_action('add_meta_boxes', 'pps_lead_meta_box');

/** Dashboard warning when a request could not be emailed. */
function pps_failed_leads_notice() {
  if (!current_user_can('edit_posts')) {
    return;
  }
  $failed = get_posts(array(
    'post_type'      => 'pps_lead',
    'post_status'    => 'private',
    'posts_per_page' => 1,
    'fields'         => 'ids',
    'meta_key'       => 'pps_mail_status',
    'meta_value'     => 'failed',
    'date_query'     => array(array('after' => '7 days ago')),
  ));
  if ($failed) {
    printf(
      '<div class="notice notice-error"><p><strong>Pro Painting Services:</strong> some quote requests could not be emailed. Check <a href="%s">Quote Requests</a> and the WP Mail SMTP settings.</p></div>',
      esc_url(admin_url('edit.php?post_type=pps_lead'))
    );
  }
}
add_action('admin_notices', 'pps_failed_leads_notice');
