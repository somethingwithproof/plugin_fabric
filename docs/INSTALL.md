# Install Fabric and check the first sweep

Start with a staging instance of Cacti 1.2.31 or later. Use PHP 8.2 or
later for the web server, CLI and poller. This development build has
fixture and simulator coverage. Hardware qualification is still open.

## Verify the package

From a clean plugin checkout at the intended revision, use Git, tar,
GNU gettext and Python 3.9 or later. Record the commit alongside the
archive because several development builds can share a version in `INFO`.

```sh
revision=$(git rev-parse --verify HEAD)
preview=$(mktemp -d)
git archive --prefix=fabric/ -o "$preview/fabric.tar" "$revision"
tar -xf "$preview/fabric.tar" -C "$preview"
(cd "$preview/fabric" && sh locales/build_gettext.sh --check)
```

Continue only if the translation template is current and the compiled
catalogs pass. For a fresh installation, copy the extracted `fabric`
directory to `plugins/fabric` under the Cacti root. Confirm that
`plugins/fabric/INFO` exists. The installer needs to copy the port query
into Cacti's `resource/script_server/` directory.

1. Open **Configuration > Plugins** in the Cacti console. Install and
   enable **InfiniBand Fabric**. Check the [realm assignments](../README.md#access-roles).
2. Open **Management > Fabric Health** as a Fabric Admin. Check that the
   templates and port query are present. A conflicting query file or
   symbolic link can prevent installation.
3. From the Cacti root, run the following as the poller user.

   ```sh
   php plugins/fabric/cli/fabric.php health --format=json
   ```

   Before adding a fabric, expect `schema_current` to be `true`,
   `summary.fabrics` to be `0` and `fabrics` to be an empty list. This
   checks stored state without touching hardware. Review `warnings` even
   on exit 0. A failing report exits 1.

## Prepare a diagnostics poller

The following checks use the main poller and the diagnostics backend.
For NVIDIA UFM, follow the [REST and vault instructions](../README.md#nvidia-ufm-rest-backend-and-credential-vault)
instead of granting local device access.

Install the distribution's `infiniband-diags` package on a host with a
local InfiniBand port. Set **Configuration > Settings > Fabrics > Tool
Directory** to the absolute directory containing `perfquery`,
`ibnetdiscover` and `iblinkinfo`. The default is `/usr/sbin`. Use
root-owned tools and directory, with no group or world write permissions
and no set-ID bits on the tools. Run the poller as a dedicated unprivileged
account.

The tools open the port's `umad` device for both reading and writing.
Membership in the device group grants management access beyond the
plugin's read operations. Have the host and fabric administrators review
the [proposed udev rule and distribution checks](research/privileges.md#least-privilege-grant).
Use a dedicated group with mode `0660` for approved `umad` devices and
leave `issm` devices restricted. The rule has not been validated per
distribution. After applying the site's policy, start a new poller session
and check access as that account. Substitute the device for the chosen port.

```sh
device=/dev/infiniband/umad0
id
ls -l "$device"
test -c "$device" && test -r "$device" && test -w "$device"
```

Confirm an unrelated account lacks access before enabling collection.

## Collect and graph one port

In **Management > Fabric Admin**, add an enabled fabric. Select
**Diagnostics tools**, the main poller, the local adapter name and its
port number. Align the sweep interval with the Cacti polling interval.
The form accepts **60 to 3,600 seconds** and defaults to **300**. Reusing
one sample across polls can show a false zero rate.

Read the fabric ID from the health report. Wait for the scheduled sweep
or run the following as the assigned poller user, replacing `1` with that ID.

```sh
php plugins/fabric/fabric_sweep.php --fabric=1
php plugins/fabric/cli/fabric.php health --format=json
```

Look for a recent `discovery_success`, `current` freshness and the
expected `nodes_total`. Check `discovery_error`, `links_error` and
`nodes_sweep_failed`. A count of zero swept nodes can mean the next
collection is not due yet. Map one discovered node to a Cacti device
in **Fabric Admin**. Use the **Fabric Port** data query to create graphs
for one port. Keep the script timeout at least 25 seconds and allow two
successful samples for rates.

| Fabric Port graph | What to check |
| --- | --- |
| Traffic | Transmit and receive bytes per second and packet rates. The graph converts data counts to bytes using four bytes per count. |
| Errors | Rates of symbol errors, link recoveries, link down events, receive errors and drops. Correlate changes with the peer port. |
| Congestion | Discards and constraint errors are packets per second. `PortXmitWait` counts ticks per second with data queued but no credit or arbitration. A rise suggests contention. Tick length varies by hardware, so avoid converting to seconds or percent. |
| State | Compare active lanes and speed rank with the expected link. Check logical state and sample age. Diagnostics can report unknown degradation when configured limits are unavailable. |
| Alert Rates | Use the five sampled GAUGE rates for Thold thresholds on symbol errors, receive errors, link down events, transmit discards and wait ticks. Keep DERIVE counters for graphing. |

The plugin never resets counters. A decrease after another tool resets
them, a reboot or a link retrain can leave a gap. Capped basic counters
and unsupported values read as unknown (`U`). Hardware without extended
counters can reach a cap quickly, including the 32-bit transmit wait
counter. See [counter handling](research/counters.md) and
[wait units](research/portxmitwait.md).

## Size the pilot

The [scale test](research/scale.md) used simulated tools at 112, 1,010
and 9,992 ports. At the largest size, topology plus one node took 2.71
seconds. The five graphs together used 27 poller items per port in the
33-port switch test. A production size limit and a safe minimum interval
still require [live measurements](research/mad-budget.md). Measure sweep
duration, poller load and fabric management traffic before expanding.
