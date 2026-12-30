<?php

defined( 'ABSPATH' ) || exit;

/**
 * A helper class for insert or update post data.
 *
 * @package Really Simple CSV Importer
 */
class RSCSV_Import_Post_Helper
{
    const CFS_PREFIX = 'cfs_';
    const SCF_PREFIX = 'scf_';
    
    /**
     * @var $post WP_Post object
     */
    private $post;
    
    /**
     * @var $error WP_Error object
     */
    private $error;
    
    /**
     * Add an error or append additional message to this object.
     *
     * @param string|int $code Error code.
     * @param string $message Error message.
     * @param mixed $data Optional. Error data.
     */
    public function addError($code, $message, $data = '')
    {
        if (!$this->isError()) {
            $e = new WP_Error();
            $this->error = $e;
        }
        $this->error->add($code, $message, $data);
    }
    
    /**
     * Get the error of this object
     *
     * @return (WP_Error)
     */
    public function getError()
    {
        if (!$this->isError()) {
            $e = new WP_Error();
            return $e;
        }
        return $this->error;
    }
    
    /**
     * Check the object has some Errors.
     *
     * @return (bool)
     */
    public function isError()
    {
        return is_wp_error($this->error);
    }
    
    /**
     * Set WP_Post object
     *
     * @param (int) $post_id Post ID
     */
    protected function setPost($post_id)
    {
        $post = get_post($post_id);
        if (is_object($post)) {
            $this->post = $post;
        } else {
            $this->addError('post_id_not_found', __('Provided Post ID not found.', 'really-simple-csv-importer'));
        }
    }
    
    /**
     * Get WP_Post object
     *
     * @return (WP_Post|null)
     */
    public function getPost()
    {
        return $this->post;
    }
    
    /**
     * Get object by post id.
     *
     * @param (int) $post_id Post ID
     * @return (RSCSV_Import_Post_Helper)
     */
    public static function getByID($post_id)
    {
        $object = new RSCSV_Import_Post_Helper();
        $object->setPost($post_id);
        return $object;
    }
    
    /**
     * Add a post
     *
     * @param (array) $data An associative array of the post data
     * @return (RSCSV_Import_Post_Helper)
     */
    public static function add($data)
    {
        $object = new RSCSV_Import_Post_Helper();

        if ($data['post_type'] == 'attachment') {
            $post_id = $object->addMediaFile($data['media_file'], $data);
        } else {
            $post_id = wp_insert_post($data, true);
        }
        if (is_wp_error($post_id)) {
            $object->addError($post_id->get_error_code(), $post_id->get_error_message());
        } else {
            $object->setPost($post_id);
        }
        return $object;
    }
    
    /**
     * Update post
     *
     * @param (array) $data An associative array of the post data
     */
    public function update($data)
    {
        $post = $this->getPost();
        if ($post instanceof WP_Post) {
            $data['ID'] = $post->ID;
        }
        if ($data['post_type'] == 'attachment' && !empty($data['media_file'])) {
            $this->updateAttachment($data['media_file']);
            unset($data['media_file']);
        }
        $post_id = wp_update_post($data, true);
        if (is_wp_error($post_id)) {
            $this->addError($post_id->get_error_code(), $post_id->get_error_message());
        } else {
            $this->setPost($post_id);
        }
    }
    
    /**
     * Set meta fields by array
     *
     * @param (array) $data An associative array of metadata
     */
    public function setMeta($data)
    {
        $scf_array = array();
        foreach ($data as $key => $value) {
            // The attached file path is set only through the checked attachment code,
            // not as a free meta column (it would skip the uploads-directory check).
            if (in_array($key, array('_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes'), true)) {
                $this->addError('protected_meta_key', sprintf(__('The meta key "%s" cannot be imported.', 'really-simple-csv-importer'), $key));
                continue;
            }
            $is_cfs = 0;
            $is_scf = 0;
            $is_acf = 0;
            if (strpos($key, self::CFS_PREFIX) === 0) {
                $this->cfsSave(substr($key, strlen(self::CFS_PREFIX)), $value);
                $is_cfs = 1;
            } elseif(strpos($key, self::SCF_PREFIX) === 0) {
                $scf_key = substr($key, strlen(self::SCF_PREFIX));
                $scf_array[$scf_key][] = $value;
                $is_scf = 1;
            } else {
                if (function_exists('get_field_object')) {
                    if (strpos($key, 'field_') === 0) {
                        $fobj = get_field_object($key);
                        if (is_array($fobj) && isset($fobj['key']) && $fobj['key'] == $key) {
                            $this->acfUpdateField($key, $value);
                            $is_acf = 1;
                        }
                    }
                }
            }
            if (!$is_acf && !$is_cfs && !$is_scf) {
                $this->updateMeta($key, $value);
            }
        }
        $this->scfSave($scf_array);
    }
    
    /**
     * A wrapper of update_post_meta
     *
     * @param (string) $key
     * @param (string/array) $value
     */
    protected function updateMeta($key, $value)
    {
        $post = $this->getPost();
        if ($post instanceof WP_Post) {
            update_post_meta($post->ID, $key, $value);
        } else {
            $this->addError('post_is_not_set', __('WP_Post object is not set.', 'really-simple-csv-importer'));
        }
    }
    
    /**
     * A wrapper of update_field of Advanced Custom Fields
     *
     * @param (string) $key
     * @param (string/array) $value
     */
    protected function acfUpdateField($key, $value)
    {
        $post = $this->getPost();
        if ($post instanceof WP_Post) {
            if (function_exists('update_field')) {
                update_field($key, $value, $post->ID);
            } else {
                $this->updateMeta($key, $value);
            }
        } else {
            $this->addError('post_is_not_set', __('WP_Post object is not set.', 'really-simple-csv-importer'));
        }
    }
    
    /**
     * A wrapper of CFS()->save()
     *
     * @param (string) $key
     * @param (string/array) $value
     */
    protected function cfsSave($key, $value)
    {
        $post = $this->getPost();
        if ($post instanceof WP_Post) {
            if (function_exists('CFS')) {
                $field_data = array($key => $value);
                $post_data = array('ID' => $post->ID);
                CFS()->save($field_data, $post_data);
            } else {
                $this->updateMeta($key, $value);
            }
        } else {
            $this->addError('post_is_not_set', __('WP_Post object is not set.', 'really-simple-csv-importer'));
        }
    }
    
    /**
     * A wrapper of Smart_Custom_Fields_Meta()->save()
     *
     * @param (array) $data
     */
    protected function scfSave($data)
    {
        $post = $this->getPost();
        if ($post instanceof WP_Post) {
            if (class_exists('Smart_Custom_Fields_Meta') && is_array($data)) {
                $_data = array();
                $_data['smart-custom-fields'] = $data;
                $meta = new Smart_Custom_Fields_Meta($post);
                $meta->save($_data);
            } elseif(is_array($data)) {
                foreach ($data as $key => $array) {
                    foreach ((array) $array as $value) {
                        $this->updateMeta($key, $value);
                    }
                }
            }
        } else {
            $this->addError('post_is_not_set', __('WP_Post object is not set.', 'really-simple-csv-importer'));
        }
    }
    
    /**
     * A wrapper of wp_set_post_tags
     *
     * @param (array) $tags
     */
    public function setPostTags($tags)
    {
        $post = $this->getPost();
        if ($post instanceof WP_Post) {
            wp_set_post_tags($post->ID, $tags);
        } else {
            $this->addError('post_is_not_set', __('WP_Post object is not set.', 'really-simple-csv-importer'));
        }
    }
    
    /**
     * A wrapper of wp_set_object_terms
     *
     * @param (array/string) $taxonomy The context in which to relate the term to the object
     * @param (array/int/string) $terms The slug or id of the term
     */
    public function setObjectTerms($taxonomy, $terms)
    {
        $post = $this->getPost();
        if ($post instanceof WP_Post) {
            wp_set_object_terms($post->ID, $terms, $taxonomy);
        } else {
            $this->addError('post_is_not_set', __('WP_Post object is not set.', 'really-simple-csv-importer'));
        }
    }
    
    /**
     * Add attachment file. Automatically get remote file
     *
     * @param (string) $file
     * @param (array) $data
     * @return (boolean) True on success, false on failure.
     */
    public function addMediaFile($file, $data = null)
    {
        if (parse_url($file, PHP_URL_SCHEME)) {
            $file = $this->remoteGet($file);
        }
        $id = $this->setAttachment($file, $data);
        if ($id) {
            return $id;
        }
        
        return false;
    }
    
    /**
     * Add attachment file and set as thumbnail. Automatically get remote file
     *
     * @param (string) $file
     * @return (boolean) True on success, false on failure.
     */
    public function addThumbnail($file)
    {
        $post = $this->getPost();
        if ($post instanceof WP_Post) {
            if (parse_url($file, PHP_URL_SCHEME)) {
                $file = $this->remoteGet($file);
            }
            $thumbnail_id = $this->setAttachment($file);
            if ($thumbnail_id) {
                $meta_id = set_post_thumbnail($post, $thumbnail_id);
                if ($meta_id) {
                    return true;
                }
            }
        }
        
        return false;
    }
    
    /**
     * A wrapper of wp_insert_attachment and wp_update_attachment_metadata
     *
     * @param (string) $file
     * @param (array) $data
     * @return (int) Return the attachment id on success, 0 on failure.
     */
    public function setAttachment($file, $data = array())
    {
        $post = $this->getPost();
        if ( $file && file_exists($file) ) {
            // Only register files that live inside the uploads directory, so a CSV cannot
            // turn arbitrary server files (wp-config.php, logs, ...) into attachments.
            $upload_dir = wp_upload_dir();
            $real_file  = $this->getUploadsPath($file);
            if ( ! $real_file ) {
                return 0;
            }
            $file = $real_file;

            $filename       = basename($file);
            $wp_filetype    = wp_check_filetype_and_ext($file, $filename);
            $ext            = empty( $wp_filetype['ext'] ) ? '' : $wp_filetype['ext'];
            $type           = empty( $wp_filetype['type'] ) ? '' : $wp_filetype['type'];
            // Reject files whose real content does not match an allowed type.
            if ( ! $ext || ! $type || ! in_array($type, get_allowed_mime_types(), true) ) {
                $this->addError('invalid_attachment_type', __('Sorry, this file type is not permitted for security reasons.', 'really-simple-csv-importer'));
                return 0;
            }
            $proper_filename= empty( $wp_filetype['proper_filename'] ) ? '' : $wp_filetype['proper_filename'];
            $filename       = ($proper_filename) ? $proper_filename : $filename;
            $filename       = sanitize_file_name($filename);

            $guid           = $upload_dir['baseurl'] . '/' . _wp_relative_upload_path($file);

            $attachment = array_merge(array(
                'post_mime_type'    => $type,
                'guid'              => $guid,
                'post_title'        => $filename,
                'post_content'      => '',
                'post_status'       => 'inherit'
            ), $data);
            $attachment_id          = wp_insert_attachment($attachment, $file, ($post instanceof WP_Post) ? $post->ID : null);
            $attachment_metadata    = wp_generate_attachment_metadata( $attachment_id, $file );
            wp_update_attachment_metadata($attachment_id, $attachment_metadata);
            return $attachment_id;
        }
        // On failure
        return 0;
    }

    /**
     * Resolve a local file path and make sure it is inside the uploads directory.
     *
     * @param (string) $file
     * @return (string|false) The real path, or false (with an error added) if the file is outside uploads.
     */
    protected function getUploadsPath($file)
    {
        $upload_dir = wp_upload_dir();
        $real_base  = realpath($upload_dir['basedir']);
        $real_file  = ($file && file_exists($file)) ? realpath($file) : false;
        if ( ! $real_base || ! $real_file || 0 !== strpos($real_file, trailingslashit($real_base)) ) {
            $this->addError('invalid_attachment_path', __('The attachment file must be inside the uploads directory.', 'really-simple-csv-importer'));
            return false;
        }
        return $real_file;
    }

    /**
     * A wrapper of update_attached_file
     *
     * @param (string) $value
     */
    protected function updateAttachment($value)
    {
        $post = $this->getPost();
        if ($post instanceof WP_Post) {
            // Same rule as setAttachment(): the file must be inside the uploads directory.
            $real_file = $this->getUploadsPath($value);
            if ( ! $real_file ) {
                return;
            }
            update_attached_file($post->ID, $real_file);
        } else {
            $this->addError('post_is_not_set', __('WP_Post object is not set.', 'really-simple-csv-importer'));
        }
    }

    /**
     * Download a remote file into the uploads directory.
     *
     * The file goes through wp_handle_sideload(), so its extension and real content
     * are checked against the allowed MIME types (a URL such as https://example.com/x.php
     * is rejected instead of being written to uploads as x.php).
     *
     * @param (string) $url
     * @param (array) $args Unused. Kept for backward compatibility.
     * @return (string) file path, or an empty string on failure
     */
    public function remoteGet($url, $args = array())
    {
        if (!$url) {
            return '';
        }

        if (!function_exists('download_url') || !function_exists('wp_handle_sideload')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }

        // download_url() uses wp_safe_remote_get(), which blocks requests to internal hosts.
        $tmp = download_url($url);
        if (is_wp_error($tmp)) {
            $this->addError($tmp->get_error_code(), $tmp->get_error_message());
            return '';
        }

        $filename = sanitize_file_name(wp_basename((string) wp_parse_url($url, PHP_URL_PATH)));
        $file_array = array(
            'name'     => $filename,
            'tmp_name' => $tmp,
            'error'    => 0,
            'size'     => filesize($tmp),
        );

        $result = wp_handle_sideload($file_array, array('test_form' => false));
        if (!empty($result['error'])) {
            wp_delete_file($tmp);
            $this->addError('remote_get_failed', $result['error']);
            return '';
        }

        return $result['file'];
    }
    
    /**
     * Unset WP_Post object
     */
    public function __destruct()
    {
        unset($this->post);
    }
}