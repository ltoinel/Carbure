/**
 * Devices Module
 *
 * Administration > Devices (administrators, #576): every device of the platform, the
 * installations of the mobile apps and the web browsers of every user (GET /device/all),
 * filtered by user, and the removal of one of them after a confirmation (DELETE
 * /device/all). Removing a device does not close its session: « sign out everywhere »
 * of the user in the Users tab does.
 *
 * @module devicesModule
 */

/**
 * Devices shown: those of the user chosen, all of them otherwise
 * @param {Array<{user_id: number}>} devices - Devices of GET /device/all
 * @param {number|string} userId - Id of the user chosen, '' for every user
 * @returns {Array} The devices shown, in the order received (the last used first)
 */
export function devicesOfUser(devices, userId) {
    const all = devices || [];
    return userId === '' || userId === null || userId === undefined ? all : all.filter(d => d.user_id === Number(userId));
}

/**
 * Users who have at least one device, by name, for the filter
 * @param {Array<{user_id: number, username: string}>} devices - Devices of GET /device/all
 * @returns {Array<{id: number, username: string, count: number}>}
 */
export function deviceOwners(devices) {
    const owners = new Map();
    for (const device of devices || []) {
        const owner = owners.get(device.user_id) || { id: device.user_id, username: device.username, count: 0 };
        owner.count++;
        owners.set(device.user_id, owner);
    }
    return [...owners.values()].sort((a, b) => String(a.username).localeCompare(String(b.username)));
}

/**
 * Creates the devices mixin for Vue components
 * @param {Function} getApiService - Returns the API service
 * @returns {Object} Vue mixin
 */
export function createDevicesModule(getApiService) {
    return {
        data() {
            return {
                // Devices of every user (GET /device/all)
                allDevices: [],
                loadingAllDevices: false,
                allDevicesError: null,
                // Id of the user whose devices are shown, '' for every user
                devicesUserId: ''
            };
        },

        computed: {
            /** @returns {Array} The devices of the user chosen */
            shownDevices() {
                return devicesOfUser(this.allDevices, this.devicesUserId);
            },

            /** @returns {Array} The users having devices */
            devicesOwners() {
                return deviceOwners(this.allDevices);
            }
        },

        methods: {
            /**
             * Loads every device of the platform
             * @returns {Promise<void>}
             */
            async loadAllDevices() {
                this.loadingAllDevices = true;
                this.allDevicesError = null;
                try {
                    this.allDevices = await getApiService().fetchAllDevices();
                    if (this.devicesUserId !== '' && !this.allDevices.some(d => d.user_id === Number(this.devicesUserId))) {
                        this.devicesUserId = '';
                    }
                } catch (error) {
                    this.allDevices = [];
                    this.allDevicesError = this.apiErrorText(error);
                } finally {
                    this.loadingAllDevices = false;
                }
            },

            /**
             * Name shown for a device: the name of the phone, or the browser read in its User-Agent
             * @param {Object} device - Device of GET /device/all
             * @returns {string}
             */
            adminDeviceName(device) {
                if (device.kind === 'browser') {
                    return this.browserName(device.name);
                }
                return device.name || this.t('unnamedDevice');
            },

            /**
             * Removes a device after confirmation; the focus goes to the list (the row is gone)
             * @param {Object} device - Device of GET /device/all
             * @returns {Promise<void>}
             */
            async removeAnyDevice(device) {
                const name = this.adminDeviceName(device);
                const removed = await this.askConfirm({
                    title: this.t('deleteDevice'),
                    message: this.t('confirmDeleteAnyDevice', { name, user: device.username }),
                    warning: this.t('deleteDeviceSessionWarning', { user: device.username }),
                    confirmLabel: this.t('deleteDevice'),
                    icon: 'delete',
                    danger: true,
                    action: () => getApiService().deleteAnyDevice(device.kind, device.id)
                });
                if (!removed) {
                    return;
                }
                this.allDevices = this.allDevices.filter(d => !(d.kind === device.kind && d.id === device.id));
                if (!this.shownDevices.length) {
                    this.devicesUserId = '';
                }
                this.showToast(this.t('deviceDeleted'));
                this.$nextTick(() => {
                    const heading = typeof document !== 'undefined' ? document.getElementById('admin-devices-title') : null;
                    if (heading) {
                        heading.focus();
                    }
                });
            }
        }
    };
}
