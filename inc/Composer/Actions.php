<?php

namespace Hybrid\DevTools\Composer;

use Composer\Script\Event;
use Composer\Util\Filesystem;
use Hybrid\DevTools\Composer\Util\Arr;
use Hybrid\DevTools\Composer\Util\Filesystem as UtilFilesystem;

class Actions {

    /**
     * @see https://github.com/mailpoet/mailpoet/blob/trunk/mailpoet/tools/install.php#L9C1-L13C3
     * @var array<string>
     */
    protected static array $tools = [
        'composer-normalize.phar' => [
            'url' => 'https://github.com/ergebnis/composer-normalize/releases/download/2.59.0/composer-normalize.phar',
            'ver' => '2.59.0',
        ],
        'php-scoper.phar'         => [
            'url' => 'https://github.com/humbug/php-scoper/releases/download/0.19.0/php-scoper.phar',
            'ver' => '0.19.0',
        ],
        'pint.phar'               => [
            'url' => 'https://github.com/laravel/pint/releases/download/v1.33.0/pint.phar',
            'ver' => 'v1.33.0',
        ],
        'psalm.phar'              => [
            'url' => 'https://github.com/vimeo/psalm/releases/download/7.41.0/psalm.phar',
            'ver' => '7.41.0',
        ],
        'parallel-lint.phar'      => [
            'url' => 'https://github.com/php-parallel-lint/PHP-Parallel-Lint/releases/download/v1.4.0/parallel-lint.phar',
            'ver' => 'v1.4.0',
        ],
    ];

    protected static string $tools_bin_path;

    protected static string $tools_configs_path;

    public static function downloadTools( Event $event ) {
        $io = $event->getIO();

        if ( ! $event->isDevMode() ) {
            $io->write( 'Not downloading dependencies, due to not being in dev mode.' );
            return;
        }

        $composer           = $event->getComposer();
        $composer_root_path = dirname( $composer->getConfig()->get( 'bin-dir' ), 2 );
        $extras             = $composer->getPackage()->getExtra();
        $filesystem         = new UtilFilesystem( new Filesystem() );
        $bin_path           = 'bin-dev/tools';
        $configs_path       = 'bin-dev/tools/configs';
        $additional_tools   = [];
        $skip_tools         = false;
        $skip_config        = false;
        $overwrite_configs  = false;

        if ( Arr::exists( $extras, 'hybrid-dev-tools' ) ) {
            $tools_config = $extras['hybrid-dev-tools'];

            $skip_tools        = Arr::get( $tools_config, 'skip-tools', false );
            $skip_config       = Arr::get( $tools_config, 'skip-configs', false );
            $overwrite_configs = Arr::get( $tools_config, 'overwrite-configs', false );
            $bin_path          = $filesystem->filesystem->normalizePath( Arr::get( $tools_config, 'bin-path', $bin_path ) );
            $configs_path      = $filesystem->filesystem->normalizePath( Arr::get( $tools_config, 'configs-path', $configs_path ) );
            $additional_tools  = Arr::get( $tools_config, 'tools', [] );
        }

        self::$tools_bin_path     = $composer_root_path . '/' . $bin_path;
        self::$tools_configs_path = $composer_root_path . '/' . $configs_path;
        self::$tools              = array_merge( self::$tools, $additional_tools );

        if ( ! $skip_tools ) {
            foreach ( self::$tools as $name => $data ) {
                fwrite( STDERR, "Processing '$name'\n" );

                $ver_file  = self::$tools_bin_path . '/.' . $filesystem->name( $name ) . '-ver';
                $tool_path = self::$tools_bin_path . "/$name";

                if ( self::needsDownload( $ver_file, $tool_path, $data['ver'] ) ) {
                    self::downloadFile( $data['url'], $tool_path, file_exists( $tool_path ) );

                    // Recorded only once the tool is in place, so a failed
                    // download is retried on the next run.
                    $filesystem->writeContent( $data['ver'], $ver_file );
                } else {
                    fwrite( STDERR, sprintf( "- skipped (%s version already exists).\n", $data['ver'] ) );
                }
            }
        }

        if ( ! $skip_config ) {
            $configs_source = dirname( __DIR__, 2 ) . '/bin/configs';
            $configs_target = self::$tools_configs_path;

            $files = $filesystem->glob( "$configs_source/*" );

            foreach ( $files as $file ) {
                $file_name   = basename( $file );
                $target_file = "$configs_target/$file_name";

                if ( $overwrite_configs || ! file_exists( $target_file ) ) {
                    fwrite( STDERR, "Copying '$file' to '$configs_target'.\n" );
                    $filesystem->copyFile( $file, $target_file );
                } else {
                    fwrite( STDERR, "Skipped copying '$file' (already exists).\n" );
                }
            }

        }
    }

    /**
     * Whether a tool must be downloaded: its recorded version differs from
     * the wanted one, or the tool file itself is missing.
     */
    public static function needsDownload( string $ver_file, string $tool_path, string $ver ): bool {
        return ! file_exists( $tool_path )
            || ! file_exists( $ver_file )
            || file_get_contents( $ver_file ) !== $ver;
    }

    /**
     * Downloads a tool and puts it in place only when it arrived whole.
     *
     * The download goes to a temporary file first. A phar must open with a
     * valid signature, which a connection cut short never has. Throws on any
     * failure and leaves the existing file untouched.
     */
    public static function downloadFile( $url, $file_path, $force_download ) {
        fwrite( STDERR, sprintf( "%s.\n", $force_download ? '- updating' : '- downloading' ) );
        fwrite( STDERR, "-- to path: '$file_path'.\n" );

        $filesystem = new UtilFilesystem( new Filesystem() );
        $content    = @file_get_contents( $url );

        if ( $content === false || $content === '' ) {
            throw new \RuntimeException( "Could not download '$url'." );
        }

        // Phar wants a .phar extension, so the temporary name keeps it.
        $tmp_path = preg_replace( '/(\.phar)?$/', '.download$1', $file_path, 1 );

        if ( ! $filesystem->writeContent( $content, $tmp_path ) ) {
            throw new \RuntimeException( "Could not write '$tmp_path'." );
        }

        if ( str_ends_with( $file_path, '.phar' ) ) {
            try {
                $phar = new \Phar( $tmp_path );
                unset( $phar );
            } catch ( \Throwable $e ) {
                @unlink( $tmp_path );

                throw new \RuntimeException( "The download from '$url' is not a valid phar (" . strlen( $content ) . " bytes): {$e->getMessage()}" );
            }
        }

        if ( file_exists( $file_path ) ) {
            $filesystem->unlinkOrRemove( $file_path );
        }

        if ( ! rename( $tmp_path, $file_path ) ) {
            throw new \RuntimeException( "Could not move '$tmp_path' to '$file_path'." );
        }

        fwrite( STDERR, sprintf( "--- successfully %s\n", $force_download ? 'updated' : 'downloaded' ) );
    }

}
