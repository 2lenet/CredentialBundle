import Encore from '@symfony/webpack-encore';

// Encore is ESM-only: when the config is loaded without the `encore` command, configure the environment
if (!Encore.isRuntimeEnvironmentConfigured()) {
    Encore.configureRuntimeEnvironment(process.env.NODE_ENV || 'dev');
}

Encore
    .addEntry('app', './assets/scripts/app.js')
    .addStyleEntry('css', './assets/styles/app.scss')
    .setOutputPath('./src/Resources/public/credential')
    .setPublicPath('/')
    .setManifestKeyPrefix('bundles/credential')
    .cleanupOutputBeforeBuild()
    .enableSassLoader()
    .enableSourceMaps(false)
    .enableVersioning(false)
    .disableSingleRuntimeChunk()
    .configureCssMinimizerPlugin((options, MinimizerPlugin) => {
        options.minify = MinimizerPlugin.cssoMinify;
    })
;

export default Encore.getWebpackConfig();
