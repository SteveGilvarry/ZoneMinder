Adding Monitors
---------------

Most network cameras can be added on one page. Click :guilabel:`Add` on the Console, enter the camera's address and login, and ZoneMinder tests the camera, picks its video links and shows the picture before anything is saved. :doc:`/userguide/gettingstarted` goes through it step by step.

Add a camera
^^^^^^^^^^^^

- **Camera address**: the address on your network, such as ``192.168.1.20``, or a link that starts with ``rtsp://``. With an address alone, ZoneMinder asks the camera for its links over ONVIF and also tries the links that common brands use. If the camera uses an unusual link, type the whole link.
- **Cameras on your network**: cameras that announce themselves over ONVIF are listed on the right. Click :guilabel:`Use this one` to fill in the address.
- **Choose pictures yourself**: after the test you can pick which of the camera's streams to record and which to look for motion on. ZoneMinder tests the two together before it uses them.
- **When to record**: *All the time* records day and night and marks motion, *Only on motion* records while something moves, and *Don't record* shows live video only. Both kinds of recording save the camera's own video without re-encoding it, and without sound. To record sound, open the monitor afterwards and tick **Whether to store the audio stream when saving an event** on the :guilabel:`Recording` tab.

A recorder with several cameras shows each camera it found, so you can add them one after the other.

With several ZoneMinder servers, use the full form instead, because it lets you choose the server.

The full form
^^^^^^^^^^^^^

Click :guilabel:`all camera settings` at the bottom of :guilabel:`Add a camera` to enter everything yourself. Use it for USB cameras, files, web sites, VNC and cameras that need special settings.

- **Scan Network**: use the :guilabel:`SCAN NETWORK` button on the Console and select the network device from the list.
- **Monitor Probe**, **ONVIF Probe** and **Presets**: use the icons on the General tab of the full form. They fill in part of the settings.

With all of these, review the tabs and confirm the settings before you save.

ZoneMinder Monitor setup includes not only the basic stream settings such as the source path and resolution but also settings related to analysis, recording, PTZ control, time stamping, RTSP re-streaming, and much more. As such, the Monitor options are divided into a set of tabs related to each category to facilitate configuration. One note regarding Monitor tabs is that it is not necessary to :guilabel:`SAVE` each tab separately. Before leaving the Monitor setup one can click :guilabel:`SAVE` on any tab to update the Monitor settings. It is recommended that Monitor entry starts with the General tab and then steps to each successive tab below. Monitor tabs are explained in more detail in the sections below.
