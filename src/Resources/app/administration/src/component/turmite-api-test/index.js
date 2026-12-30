import template from './turmite-api-test.html.twig';

const { Component, Mixin } = Shopware;
const DOMAIN = 'TurmitePayment.config.';

Component.register('turmite-api-test', {
    template,

    inject: ['systemConfigApiService'],

    mixins: [Mixin.getByName('notification')],

    data() {
        return { isLoading: false, isSuccess: false };
    },

    computed: {
        // The values of the form, also before they are saved. A sales channel without its own value uses the default one.
        settings() {
            let parent = this.$parent;
            while (parent && parent.actualConfigData === undefined) {
                parent = parent.$parent;
            }
            const all = parent?.actualConfigData ?? {};
            const own = all[parent?.currentSalesChannelId] ?? {};
            const value = (name) =>
                own[DOMAIN + name] || all.null?.[DOMAIN + name] || '';

            return { serverUrl: value('serverUrl'), apiKey: value('apiKey') };
        },
    },

    methods: {
        async test() {
            this.isLoading = true;
            try {
                const { httpClient } = this.systemConfigApiService;
                const headers = this.systemConfigApiService.getBasicHeaders();
                const { data } = await httpClient.post(
                    '_action/turmite/test',
                    this.settings,
                    { headers }
                );
                if (data.ok) {
                    this.isSuccess = true;
                    this.createNotificationSuccess({
                        title: this.$tc('turmite-api-test.title'),
                        message: this.$tc('turmite-api-test.success'),
                    });
                } else {
                    this.fail(data.reason, data.message);
                }
            } catch (error) {
                this.fail('server', error.message);
            } finally {
                this.isLoading = false;
            }
        },

        fail(reason, message) {
            this.createNotificationError({
                title: this.$tc('turmite-api-test.title'),
                message: this.$tc(`turmite-api-test.${reason}`, 0, { message }),
            });
        },
    },
});
