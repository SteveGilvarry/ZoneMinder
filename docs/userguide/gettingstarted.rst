Getting Started
===============

The intent of this section is to provide a simplified introduction to some of the basic configuration tasks that most ZoneMinder servers will require. This will include setting your Timezone, enabling Authentication, adding a Monitor (camera), adding a Zone and changing the web display Theme. Detailed explanations about each particular item can be found in their respective sections of the ZoneMinder documentation.

Having followed the :doc:`/installationguide/index` for your distribution you should now be able to load the ZoneMinder web interface which can be found at ``http://hostname-or-ip/zm``. On a new install the first page asks whether to require a login (see `First Run`_). The image below shows an example of the ZoneMinder Console, which is displayed after that. The ZoneMinder Console is the central location from which all ZoneMinder configuration and functionality can be accessed.

.. figure::  images/getting-started-first-screen.png

    ZoneMinder Console

.. note::

    Please note that in this guide the notation of :guilabel:`Link` means that you click on the specified link on the web interface to perform the specified action.

.. _first_run:

First Run
---------

On a new install the first page ZoneMinder shows is :guilabel:`Set up ZoneMinder`, which asks whether ZoneMinder should require a login:

* **Require a login (recommended):** choose a password for the **admin** account (at least 8 characters unless **PASSWORD_MIN_LENGTH** says otherwise) and click :guilabel:`Set password and continue`. ZoneMinder logs you in as admin. You can add users with their own permissions later, see :doc:`/userguide/options/options_users`.
* **Don't require a login:** click :guilabel:`Continue without a login`. Anyone who can reach the server, including any web page opened in a browser on the same network, can then view and control every camera and change every setting. Choose this only where access to the server is limited in other ways. You can turn logins on later, see `Enabling Authentication`_.

Until one of them is chosen, the web interface, the API and camera streams can't be used, and whoever opens the page first makes the choice, so open it yourself right after installing. When ``ZM_OPT_USE_AUTH`` is set in ``zm.conf`` or ``conf.d`` (see :doc:`/userguide/configfiles`), the system owner has already decided: with it on the page only asks for the admin password, with it off the page doesn't appear. The privacy and telemetry page follows.

.. _timezone_config:

Setting Timezone
----------------

ZoneMinder allows you to specify the Timezone in the web interface. Please set up before moving forward so that your saved events, logfiles and timestamp overlays contain correct time information. The Timezone can be changed using the following steps.

* Click :guilabel:`Options` at the top of the Console. It opens on the :guilabel:`General` page.
* Choose your time zone at **Time zone** and click :guilabel:`Save changes`. If it does not match the clock of the ZoneMinder computer, the page says so.

.. figure:: images/options-general.png

    The General page of Options

Enabling Authentication
-----------------------

Authentication (**OPT_USE_AUTH**) is set on the first-run page of a new install (see `First Run`_). An install upgraded from an older version keeps the setting it had, and one set up without a login has it off. If yours has authentication off, we strongly recommend turning it on: with it off, anyone who can reach ZoneMinder can do everything, and so can any web page opened in a browser on the same network. To turn it on:

* Click :guilabel:`Options` in the top bar, then :guilabel:`Login and users`.
* Turn on **Require a login** and click :guilabel:`Save changes`. The next page you open is the login page shown below.

.. figure:: images/options-login.png

    The Login and users page of Options

Installing or upgrading with ``zmupdate.pl -f`` (the packages do this) sets a random **AUTH_HASH_SECRET**. If it still reads ``...Change me to something unique...`` on the :guilabel:`Authentication` tab under :guilabel:`All settings`, enter a random string there.

.. image:: images/getting-started-login.png
    :width: 350px
    :class: no-scaled-link

.. sidebar:: Note

    If the **admin** account still has the password **admin** (installs set up before the first-run page, or set up without a login), log in with it once: ZoneMinder then asks you to choose a new password before it logs you in.

Establish Login Password
------------------------

ZoneMinder creates a user with username **admin** and password **admin**. On a new install the first-run page replaces that password. Where it is still **admin**, ZoneMinder accepts it only to replace it, because everyone knows it: the login page asks you to enter it again and choose a new one, and logs you in with the new one. Until then the API, stream URLs and ``zmu`` refuse it, for every account. The password for the admin user, and any other user, can be changed later by following the steps below.

* Click on the :guilabel:`Options` link in the top bar of the web interface.
* Click :guilabel:`Login and users`, then :guilabel:`Edit` next to **admin**.
* Enter new password in :guilabel:`New Password` and :guilabel:`Confirm Password` boxes.
* Click :guilabel:`Save` to update password. 
* Additional users can be created with flexible levels of access. Refer to :doc:`/userguide/options/options_users`.

Understanding the Web Console
-----------------------------

Before we proceed, let's spend a few minutes understanding the key functions of the web Console. At any time you can return to the Console by clicking the :guilabel:`Console` link. For the sake of illustration, we are going to use an existing ZoneMinder server already configured with several Monitors and showing recorded events.

.. figure:: images/getting-started-understand-console.png

    ZoneMinder Console for Existing Configured Server

This is the Console window in ZoneMinder and shows a summary of your Monitors, associated events, Zones, server status and links to other available functionality. A brief description of many of these items is given below. Each section has a much more detailed description contained in the ZoneMinder documentation.

[A] Options
    The Options menu lets you configure many aspects of ZoneMinder. Refer to :doc:`options`.
[B] Log
    This brings up a color coded log window that shows various system and component level logs. This window is useful if you are trying to diagnose issues. Refer to :doc:`logging`.
[C] Groups
    ZoneMinder allows you to group Monitors for logical separation. This option lets you create new groups, associate Monitors to them and edit/delete existing groups.
[D] Filters
    Filters are a powerful mechanism to perform actions when certain conditions are met. ZoneMinder comes with some preset filters that keep a tab of disk space and others. Many users create their own filters for more advanced actions like sending emails when certain events occur and more. Refer to :doc:`filterevents`.
[E] Cycle
    The Cycle option allows you to rotate between live views of each configured Monitor.
[F] Montage
    The Montage option shows a collage of your Monitors. You can customize the placement size and location on the web interface.
[G] Montage Review
    Allows you to simultaneously view past events for different Monitors. Note that this is a very resource intensive page and its performance will vary based on your system capabilities.
[H] Audit Events Report
    This is more of a power user feature. This option looks for recording gaps in events and recording issues in mp4 files.
[I] Current User
    This shows the currently logged in user.
[J] Run State
    ZoneMinder allows you to maintain 'Run States'. A Run State is essentially a snapshot that records the state of each Monitor and you can switch between states easily. For example, you might have a Run State defined that switches all monitors the 'None' Record mode while another state that sets some of the monitors to the 'On Motion' Record mode. Why would you want this? A great example is to disable recording when you are at home and enable when you are away, based on time of day or other triggers. You can switch states by selecting an appropriate state manually, or do it automatically via cron jobs, for example. An example of using a cron job to automatically switch is provided in the :ref:`FAQ <runstate_cron_example>`. If you click on the :guilabel:`RUNNING` link, ZoneMinder displays a popup that allows you to select or define additional Run States. ZoneMinder provides a few pre-defined Run States and you can also add your own Run States here.

.. image:: images/getting-started-runstates.png
    :width: 350px
    :align: left
    :class: no-scaled-link

.. sidebar:: Run States

    ZoneMinder Run States window allows selection of pre-defined Run States or entry of new Run States. ZoneMinder comes with pre-defined Run States of default, Stop and Restart.

[K] System Info
    This section shows information about the ZoneMinder server hardware.
[L] Function
    This shows how ZoneMinder deals with Monitor stream capture, analysis and recording. The current state of each Monitor capture, analysis and recording settings is summarized here.
[M] Source
    This is the Source column that tells you the type of the camera - if its an IP camera, a USB camera or more. In this example, they are all IP cameras. Green means the monitor is running. Red means there is something wrong with that camera.
[N] Events
    This is the core of ZoneMinder - recording events. It gives you a count of how many events were recorded over the hour, day, week, month.
[O] Zones
    This indicates number of Zones defined. Click in this link to define Zones for your monitor. Zones are areas within the camera that you mark as 'hotspots' for motion detection. Simply put, when you first configure your Monitors (cameras), by default ZoneMinder uses the entire field of view of the camera to detect motion. You may not want this. You may want to create Zones specifically for detecting motion and ignore others. For example, lets consider a room with a fan that spins. You surely don't want to consider the fan moving continuously a reason for triggering a record? Probably not - in that case, you'd leave the fan out while making your zones. Refer to :doc:`definezone`.
[P] Console Filter
    This is a visual filter which lets you filter the console display based on text you enter. While this may not be particularly useful for small systems, ZoneMinder is also used in larger installations with well over 200+ cameras and this visual filter helps reduce the monitors you are viewing at one time.

Adding Monitors
---------------

Now that we have a basic understanding of the Console web interface, lets go about adding a new Monitor. In ZoneMinder the source of a video stream is called a Monitor and this can come from many types of sources, most commonly from an IP camera.

.. sidebar:: Note

  This is meant to be a simple example. For a more detailed explanation of other options available when creating a monitor, please see :doc:`/userguide/definemonitor`

You need the camera's address on your network and its login. The login is the camera's own, often **admin** and the password chosen when the camera was set up. The email address and password of a phone app usually do not work.

* Click :guilabel:`Add` on the Console. The :guilabel:`Add a camera` page opens and looks for cameras on your network. Click :guilabel:`Use this one` next to the camera you want, or type its address.

.. figure:: images/add-camera.png

    Adding a Camera - Address and Login

* Type the username and password and click :guilabel:`Check camera`. ZoneMinder connects to the camera and finds its video links, which can take up to 45 seconds. Nothing is saved yet.
* When the camera works you see its picture. Many cameras send a large and a small picture at the same time. ZoneMinder records the best one and looks for motion on a smaller one, which needs much less processing power.

.. figure:: images/add-camera-ready.png

    Adding a Camera - Name and Recording

* Give the camera a name, such as Garage, and choose when to record: all the time, only on motion, or not at all.
* Click :guilabel:`Add camera`, then :guilabel:`Watch live` to see it.

If the camera does not work, the page says what went wrong and what to check: nothing answered at the address, the camera refused the login, or the camera is not sharing its video. :guilabel:`Technical details` has more to go on, and never shows the password.

For USB cameras, files, web sites and cameras that need special settings, click :guilabel:`all camera settings` at the bottom of the page. That opens the full form described in :doc:`definemonitor`.

The new monitor is now on the Console:

.. figure:: images/getting-started-add-monitor-ready.png

    Console with Configured Monitor

Adding Zones
------------

After adding a Monitor the next step is to define Zones which will be used for image analysis. By default each added Monitor has one zone defined which covers the full area captured by the camera. In most cases this is not very useful, especially if you intend to capture specific events such as a door opening or an object entering a specific area. Let's define a new Zone appropriate for this Monitor. This new Zone will help to reduce the number of events captured and space required on your storage system. 

* Referring to the Console image above, click on the :guilabel:`1` on the right side of the Garage Monitor row. This brings up the Zones window for the Garage Monitor shown below.

.. figure:: images/getting-started-zones.png

    Configuring Zones - Zone List

* Click on :guilabel:`+ADD NEW ZONE` to define a new Zone for this Monitor.

.. figure:: images/getting-started-zones-new.png

    Configuring Zones - Defining Zone Analysis and Zone Area

* **Name:** Enter a descriptive name for this specific Zone. In this example we want to limit the analysis to the driveway so let's use that as its name. Having well defined Zone names can be helpful when filtering events or reviewing logfiles.
* **Preset:** For new users of ZoneMinder it is best to start with the available Presets and make changes from there. Zone definition and proper setting of the available parameters to optimize each unique camera stream takes some time to learn. From the Preset pulldown menu, select :guilabel:`Best, High Sensitivity` for this Zone example.
* **Points:** You can either drag the corner vertex points as required or enter the X and Y coordinates directly in the table. Additional points can be added by clicking the :guilabel:`+` on any existing point.
* Click :guilabel:`Save` to complete the definition for the Driveway Zone.

.. figure:: images/getting-started-zones-delete.png

    Configuring Zones - Deleting the Default All Zone

* Delete the initial default 'All' Zone by selecting the :guilabel:`Mark` checkbox in the 'All' Zone row. Click :guilabel:`Delete` to remove the Zone.
* Congratulations! You have now defined a Monitor and appropriate Zone for a typical use case.

.. figure:: images/getting-started-zones-final.png

    A Fully Configured Zone

Selecting Themes
----------------

When you first install ZoneMinder, the web interface uses what is called the Base theme. It is worthwhile to note that ZoneMinder has Base, Classic and Dark themes available. These themes are controlled by the Skin and CSS settings found in the Options menu. 

* Click :guilabel:`Options`, choose a **Theme** on the :guilabel:`General` page and click :guilabel:`Save changes`. This is the theme everyone sees first. The theme of your current session does not change.

* To change the theme of your current session, click :guilabel:`All settings` and then the :guilabel:`This Session` tab. Changes applied here will only remain until you end the current session. This allows you to try out the different CSS themes available.

.. image:: images/getting-started-options-display.png
    :width: 500px
    :align: center
    :class: no-scaled-link

|

* Click :guilabel:`Save` at the bottom if you decide to change the session theme.

.. figure:: images/getting-started-theme-base.png

    Example of Base Theme Console

.. figure:: images/getting-started-theme-dark.png

    Example of Dark Theme Console

.. figure:: images/getting-started-theme-classic.png

    Example of Classic Theme Console

Conclusion
----------

This was a quick Getting Started guide where you were introduced to the very basics of how to set your Timezone, setup Authentication, add a Monitor (camera), define a Zone and change the ZoneMinder display Theme. We've skipped many details to keep this concise. Please refer to :doc:`options` for details about setting the various Options, :doc:`definemonitor` for details about setting up Monitors and finally :doc:`definezone` for details about setting up Zones.
