# Installation & Setup
You can install Feed Me with the in-app [Plugin Store](https://plugins.craftcms.com) or via Composer.

### Requirements

Feed Me 6.x requires Craft CMS 5.0.0 or newer.

### Craft Plugin Store

To install **Feed Me**, navigate to the _Plugin Store_ section of your Craft control panel, search for `Feed Me`, and click the _Try_ button.

### Composer

You can also add the package to your project using Composer.

1. Open your terminal and go to your Craft project:

    ```bash
    cd /path/to/project
    ```

2. Require the package with Composer:

    ```bash
    composer require craftcms/feed-me
    ```
    
3. Install the plugin:

    ```bash
    php craft plugin/install feed-me
    ```

### Permissions

::: warning
Feed Me is meant to primarily be a developer tool. The **Access Feed Me** permission lets a user create, edit, and run feeds that can create or change any supported element, including users. User feeds can set passwords, user groups, status, and even admin rights. Grant this permission only to people you’d trust as administrators.
:::
