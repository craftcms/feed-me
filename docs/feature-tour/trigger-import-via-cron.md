# Trigger Import via Cron

Feed Me does not have a built-in scheduling tool, but you can trigger feeds by [making an HTTP request](#http), or [via the CLI](#console-command).

Regardless of how you trigger an import, the work is offloaded to Craft's [queue](https://craftcms.com/docs/5.x/system/queue.html).

::: warning
Make sure your [queue configuration](https://craftcms.com/docs/5.x/system/queue.html#queue-runners) is suited for the volume and regularity of work generated from Feed Me.
If you are using the default behavior (with [`runQueueAutomatically`](https://craftcms.com/docs/5.x/reference/config/general.html#runqueueautomatically) enabled), your feeds may not process immediately.
:::

## HTTP

A feed can be triggered any time by making a request to its **Direct Feed URL**.
You can use this URL with a third-party scheduler, as a webhook endpoint (say, in a workflow or automation), or from a cron job on another server.

This URL includes a sensitive, feed-specific `passkey` that protects anonymous clients from triggering an import.

::: tip
If you suspect a passkey is compromised, you can set a new one by visiting the feed’s **Edit** screen and replacing the **Passkey** field of sufficient length and complexity.
:::

### Importing from a different URL

Add a `url` parameter to the Direct Feed URL to import from a different source for that one run, using the feed’s saved settings and field mapping:

```
https://my-project.ddev.site/index.php?action=feed-me/feeds/run-task&direct=1&feedId=1&passkey=FwafY5kg3c&url=https%3A%2F%2Fexample.com%2Ffeed-2026-12.json
```

This is useful when your source publishes each batch at a new address. The data at that URL must have the same structure as the feed’s saved source, or the mapping won’t match. Feed Me applies the same checks to this URL as to the feed’s saved one (including [`allowedPrivateHosts`](../get-started/configuration.md)), and the feed’s saved URL stays the same.

::: warning
Anyone with a feed’s passkey can use `url` to import their own content into your site, with everything the feed’s mapping allows, such as creating and updating elements and setting their status.
Only give a Direct Feed URL to services you trust as much as a person who can edit the feed, and keep it out of places others can read, such as shared logs.
:::

## Console command

You can also trigger your feed to process via a console command by passing in a comma-separated list of feed IDs to process.

```bash
# Process the feed with ID 1:
php craft feed-me/feeds/queue 1

# Process feeds with IDs 1, 2, and 3:
php craft feed-me/feeds/queue 1,2,3

# Import the first item returned by feed ID 1:
php craft feed-me/feeds/queue 1 --limit=1

# Import the second item returned by feed ID 1:
php craft feed-me/feeds/queue 1 --limit=1 --offset=1

# Log errors with individual items instead of failing:
php craft feed-me/feeds/queue 1 --continue-on-error
```

::: tip
Imports that must be executed in a specific [sequence](importing-your-content.md#sequencing) should be pushed with a single command.
:::

You can also supply a `--all` parameter to push all feeds into the queue. Note that this parameter will ignore any `--limit` and `--offset` parameters supplied.

```bash
php craft feed-me/feeds/queue --all
```

::: warning
The `feed-me/feeds/queue` command only _queues_ import jobs. To actually execute those jobs, the queue must be running—by default, the queue is triggered when your site is loaded by a client, or a control panel user is active. Projects with many feeds may benefit from setting up a [daemonized runner](https://craftcms.com/docs/5.x/system/queue.html#daemon), or manually running the queue [on a schedule](https://craftcms.com/docs/5.x/system/queue.html#cron).
:::
