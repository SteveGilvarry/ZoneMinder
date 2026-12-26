Options
=======

Options opens on a few short pages with the settings most people need. Everything else is on the tabs under :guilabel:`All settings`.

.. figure:: images/options-recordings.png

    The Recordings page

The short pages
---------------

- **General**: theme, language, date and time style, time zone, first page after login and the name of the system.
- **Login and users**: whether ZoneMinder asks for a login, how long you stay logged in, access for phone apps, and the list of users.
- **Recordings**: when old recordings are deleted, where recordings are saved, and how lists of recordings look.
- **Alerts**: a sound when a camera sees motion, and emails. Once you have saved the email settings you can send yourself a test email.
- **System**: how long logs are kept, pan and tilt controls, the check for new versions and usage information.

Change what you need and click :guilabel:`Save changes` at the bottom of the page.

Two of the rows on these pages change a filter instead of an option. **When the disk fills up** and **Delete recordings by age** use the PurgeWhenFull filter and a filter that ZoneMinder makes for you. If you have changed the rules of such a filter yourself, the page says so and links to it, and does not change it. See :doc:`filterevents`.

With more than one storage area each has its own row. Until you change one of them, the rule that ZoneMinder comes with looks only at how full the first disk is, and then deletes the oldest recordings from all of them. With several servers these rows are not offered, because every server runs every filter. Make filters for them instead.

All settings
------------

:guilabel:`All settings` lists the tabs with every option. Each option has its name, a short description and its current value. Click the question mark for a longer explanation.

To find an option, type part of its name or description in the search box, which is on every Options page. You can change and save the options it finds right there.

Some options only have an effect when another one is on. For example, the mail server is used only when **OPT_EMAIL** is on.

Restarting
----------

Some changes take effect only after ZoneMinder restarts. When you save one of those, a bar on the page tells you, with a :guilabel:`Restart now` button. Cameras stop recording briefly during a restart, so finish your other changes first. Until you restart, the web pages use the new values while the capture programs still use the old ones.

Options that a file sets
------------------------

An option that is set in ``zm.conf`` or in a file in ``conf.d`` shows its value but cannot be changed here. See :doc:`configfiles`.

.. note:: If you are looking for ``Options->Paths`` documentation, it was moved to a configuration file starting ZoneMinder 1.32. See :ref:`here <replacement_for_options_path>`.

.. _removed_options:

Options removed in 1.39.64
--------------------------

This version removes 73 options. Most were no longer read by anything, or had one sensible value.

- **Bandwidth settings** (``WEB_H_...``, ``WEB_M_...`` and ``WEB_L_...``), the bandwidth menu and each user's maximum bandwidth. ZoneMinder now uses the values that used to be the defaults of the High setting. Two of them are still options, on the Web tab: **WEB_VIEWING_TIMEOUT** and **WEB_AJAX_TIMEOUT**. The upgrade copies your High values into them.
- **X10** support: ``zmx10.pl``, its options, the Devices page and the X10 fields of a monitor. The upgrade also deletes the ``TriggersX10`` and ``Devices`` tables.
- **OPT_FFMPEG**: ZoneMinder makes videos when it can run the program in **PATH_FFMPEG**.
- **DEFAULT_ASPECT_RATIO**, **FFMPEG_OPEN_TIMEOUT**, **OPT_ADAPTIVE_SKIP**, **RAND_STREAM**, **STRICT_VIDEO_CONFIG**, **MIN_RTP_PORT**, **MAX_RTP_PORT**, the three ``MPEG_`` options and a few others.

When ``zmupdate.pl -f`` removes an option you had changed, it prints the option and its old value, except for private values such as passwords.

.. toctree::

   options/options_display
   options/options_system
   options/options_config
   options/options_api
   options/options_servers
   options/options_storage
   options/options_web
   options/options_images
   options/options_logging
   options/options_network
   options/options_email
   options/options_upload
   options/options_users
